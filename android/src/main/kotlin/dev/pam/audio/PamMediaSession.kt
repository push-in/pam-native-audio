package dev.pam.audio

import android.app.PendingIntent
import android.content.ComponentName
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.util.Log
import androidx.annotation.OptIn
import androidx.media3.common.ForwardingPlayer
import androidx.media3.common.Player
import androidx.media3.common.util.UnstableApi
import androidx.media3.session.MediaSession
import androidx.media3.session.MediaSessionService

/** What the session reports back to the player that owns it (main looper). */
internal fun interface RemoteCommandSink {
    fun onRemoteCommand(command: Int, position: Long)
}

/**
 * The app's media session (background playback, lock screen and media
 * notification), bound to at most one player: the one PHP gave track metadata.
 *
 * Opt-in: it exists only when the app's manifest declares
 * [PamAudioPlaybackService] (the `backgroundPlayback` option), so an app that
 * did not ask for it keeps the old behaviour and no foreground service.
 * Every method runs on the main looper.
 */
@OptIn(UnstableApi::class)
internal object PamMediaSession {
    private const val TAG = "PamAudio"
    private var session: MediaSession? = null
    private var service: PamAudioPlaybackService? = null
    private var warned = false

    /** Whether the generated manifest declares the playback service. */
    fun available(context: Context): Boolean = try {
        context.packageManager.getServiceInfo(ComponentName(context, PamAudioPlaybackService::class.java), 0)
        true
    } catch (_: PackageManager.NameNotFoundException) {
        false
    }

    /**
     * Puts [player] behind the session; returns false (and logs once) when the
     * app did not enable background playback.
     */
    fun attach(context: Context, id: String, player: Player, sink: RemoteCommandSink): Boolean {
        val app = context.applicationContext
        if (!available(app)) {
            if (!warned) {
                warned = true
                Log.w(TAG, "nowPlaying() needs plugins.audio.backgroundPlayback in pam-native.json; playing without a media session")
            }
            return false
        }
        detach()
        val builder = MediaSession.Builder(app, RemoteCommandPlayer(player, sink))
            .setId("pam-audio-$id")
            .setCallback(TrustedControllers(app.packageName))
        // Tapping the notification or the lock-screen entry opens the app.
        app.packageManager.getLaunchIntentForPackage(app.packageName)?.let { launch ->
            builder.setSessionActivity(
                PendingIntent.getActivity(app, 0, launch, PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT),
            )
        }
        val created = builder.build()
        session = created
        val running = service
        if (running != null) {
            running.addSession(created)
            return true
        }
        // Playback normally starts from the foreground; Media3 then promotes
        // the service to a mediaPlayback foreground service while it plays.
        // Android 8+ refuses to start a service from the background (PHP
        // starting a player while the app is hidden): play without a session.
        return try {
            app.startService(Intent(app, PamAudioPlaybackService::class.java))
            true
        } catch (error: IllegalStateException) {
            Log.w(TAG, "background playback service not started from the background: ${error.message}")
            detach()
            false
        }
    }

    /** Releases the session of [player], if it owns it. */
    fun detach(player: Player) {
        val current = session ?: return
        if ((current.player as RemoteCommandPlayer).wrappedPlayer === player) detach()
    }

    fun current(): MediaSession? = session

    internal fun serviceCreated(created: PamAudioPlaybackService) {
        service = created
        val current = session
        if (current == null) created.stopSelf() else created.addSession(current)
    }

    internal fun serviceDestroyed(destroyed: PamAudioPlaybackService) {
        if (service === destroyed) service = null
    }

    private fun detach() {
        val current = session ?: return
        session = null
        service?.let {
            it.removeSession(current)
            it.stopSelf()
        }
        // A stopping service is not reused: the next attach starts a fresh one.
        service = null
        current.release()
    }

    /**
     * Lock screen, notification, Bluetooth and car controls reach the session
     * through System UI and other trusted controllers, and the app may control
     * its own session. Other apps are refused: the exported service would
     * otherwise let any installed app read the track and drive playback.
     */
    private class TrustedControllers(private val ownPackage: String) : MediaSession.Callback {
        override fun onConnect(session: MediaSession, controller: MediaSession.ControllerInfo): MediaSession.ConnectionResult =
            if (controller.packageName == ownPackage || controller.isTrusted || session.isMediaNotificationController(controller) ||
                session.isAutoCompanionController(controller) || session.isAutomotiveController(controller)
            ) {
                MediaSession.ConnectionResult.AcceptedResultBuilder(session).build()
            } else {
                MediaSession.ConnectionResult.reject()
            }
    }
}

/**
 * The player as the session sees it: every call made through it comes from a
 * controller outside the app, so each one is reported to PHP after it runs.
 */
@OptIn(UnstableApi::class)
internal class RemoteCommandPlayer(player: Player, private val sink: RemoteCommandSink) : ForwardingPlayer(player) {
    override fun play() {
        super.play()
        sink.onRemoteCommand(COMMAND_PLAY, currentPosition)
    }

    override fun pause() {
        super.pause()
        sink.onRemoteCommand(COMMAND_PAUSE, currentPosition)
    }

    override fun setPlayWhenReady(playWhenReady: Boolean) {
        super.setPlayWhenReady(playWhenReady)
        sink.onRemoteCommand(if (playWhenReady) COMMAND_PLAY else COMMAND_PAUSE, currentPosition)
    }

    override fun seekTo(positionMs: Long) {
        super.seekTo(positionMs)
        sink.onRemoteCommand(COMMAND_SEEK, positionMs.coerceAtLeast(0))
    }

    override fun seekTo(mediaItemIndex: Int, positionMs: Long) {
        super.seekTo(mediaItemIndex, positionMs)
        sink.onRemoteCommand(COMMAND_SEEK, positionMs.coerceAtLeast(0))
    }

    override fun seekToNext() {
        super.seekToNext()
        sink.onRemoteCommand(COMMAND_NEXT, currentPosition)
    }

    override fun seekToNextMediaItem() {
        super.seekToNextMediaItem()
        sink.onRemoteCommand(COMMAND_NEXT, currentPosition)
    }

    override fun seekToPrevious() {
        super.seekToPrevious()
        sink.onRemoteCommand(COMMAND_PREVIOUS, currentPosition)
    }

    override fun seekToPreviousMediaItem() {
        super.seekToPreviousMediaItem()
        sink.onRemoteCommand(COMMAND_PREVIOUS, currentPosition)
    }

    companion object {
        const val COMMAND_PLAY = 1
        const val COMMAND_PAUSE = 2
        const val COMMAND_NEXT = 3
        const val COMMAND_PREVIOUS = 4
        const val COMMAND_SEEK = 5
    }
}

/**
 * `mediaPlayback` foreground service holding the media session. Declared only
 * by apps that enable background playback; Media3 starts and stops the
 * foreground state and the media notification with the player.
 */
@OptIn(UnstableApi::class)
class PamAudioPlaybackService : MediaSessionService() {
    override fun onCreate() {
        super.onCreate()
        PamMediaSession.serviceCreated(this)
    }

    override fun onGetSession(controllerInfo: MediaSession.ControllerInfo): MediaSession? = PamMediaSession.current()

    override fun onDestroy() {
        PamMediaSession.serviceDestroyed(this)
        super.onDestroy()
    }
}
