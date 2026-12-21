package dev.pam.audio

import android.app.ActivityManager
import android.app.Notification
import android.app.NotificationManager
import android.content.ComponentName
import android.content.Context
import android.content.pm.PackageManager
import android.media.AudioManager
import android.os.Handler
import android.os.Looper
import android.view.KeyEvent
import androidx.media3.session.MediaController
import androidx.test.core.app.ActivityScenario
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import dev.pam.nativeapp.modules.ModuleCompletion
import dev.pam.nativeapp.modules.ModuleResultStatus
import dev.pam.nativeapp.protocol.WireMap
import dev.pam.nativeapp.protocol.WireValue
import java.io.File
import java.nio.ByteBuffer
import java.nio.ByteOrder
import java.util.concurrent.CountDownLatch
import java.util.concurrent.LinkedBlockingQueue
import java.util.concurrent.TimeUnit
import java.util.concurrent.atomic.AtomicReference
import kotlin.math.PI
import kotlin.math.sin
import org.json.JSONArray
import org.json.JSONObject
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.junit.runner.RunWith

/**
 * Background playback (#126) as an app that enabled it: this APK's manifest
 * carries the service of android/src/background/AndroidManifest.xml.
 */
@RunWith(AndroidJUnit4::class)
class MediaSessionInstrumentedTest {
    private val instrumentation = InstrumentationRegistry.getInstrumentation()
    private val context: Context = instrumentation.targetContext
    private val module = AudioPlayerModule(context)
    private val service = ComponentName(context, PamAudioPlaybackService::class.java)
    private lateinit var screen: ActivityScenario<TestHostActivity>

    @Before
    fun start() {
        shell("input keyevent KEYCODE_WAKEUP")
        shell("wm dismiss-keyguard")
        screen = ActivityScenario.launch(TestHostActivity::class.java)
        val dir = File(context.filesDir, "pam-files/podcast").apply { mkdirs() }
        wav(File(dir, "ep1.wav"), 6_000)
        wav(File(dir, "ep2.wav"), 6_000)
    }

    @After
    fun stop() {
        AudioPlayers.current()?.let { player -> onMain { AudioPlayers.stop(player.id) } }
        context.packageManager.setComponentEnabledSetting(service, PackageManager.COMPONENT_ENABLED_STATE_DEFAULT, PackageManager.DONT_KILL_APP)
        screen.close()
    }

    @Test
    fun nowPlayingRunsAsAForegroundMediaSessionWithTheTrackInTheNotification() {
        play("np1", listOf("podcast/ep1.wav", "podcast/ep2.wav"), TRACKS).assertOk()
        val events = collect("np1")
        awaitEvent(events) { it.int("kind") == 2L && it.int("state") == 3L }

        val session = onMain { PamMediaSession.current() }
        assertNotNull("no media session for a player with tracks", session)
        session!!
        assertEquals("Episode 1", onMain { session.player.mediaMetadata.title?.toString() })
        assertEquals("The Show", onMain { session.player.mediaMetadata.artist?.toString() })
        waitUntil(10_000) { playbackServiceForeground() }
        waitUntil(10_000) { mediaNotificationTitle() == "Episode 1" }

        // Voice-note players without metadata never touch the session.
        play("vn", listOf("podcast/ep2.wav")).assertOk()
        waitUntil(5_000) { onMain { PamMediaSession.current() } == null }
        waitUntil(10_000) { !playbackServiceRunning() }
        waitUntil(5_000) { mediaNotificationTitle() == null }
    }

    @Test
    fun aMediaButtonPauseReachesPhpAsARemoteCommandAndPausesNatively() {
        play("np2", listOf("podcast/ep1.wav"), ONE_TRACK).assertOk()
        val events = collect("np2")
        awaitEvent(events) { it.int("kind") == 2L && it.int("state") == 3L }
        waitUntil(10_000) { playbackServiceForeground() }

        // The path of a headset, the lock screen and the notification button:
        // the system routes the key to the app's active media session.
        val audio = context.getSystemService(AudioManager::class.java)
        audio.dispatchMediaKeyEvent(KeyEvent(KeyEvent.ACTION_DOWN, KeyEvent.KEYCODE_MEDIA_PAUSE))
        audio.dispatchMediaKeyEvent(KeyEvent(KeyEvent.ACTION_UP, KeyEvent.KEYCODE_MEDIA_PAUSE))

        // Applied, then reported (as on iOS): the paused state may come first.
        val (command, _) = awaitEvents(events, { it.int("kind") == 7L }, { it.int("kind") == 2L && it.int("state") == 4L })
        assertEquals(RemoteCommandPlayer.COMMAND_PAUSE.toLong(), command.int("command"))
        assertFalse(onMain { AudioPlayers.get("np2")!!.isPlaying() })
    }

    @Test
    fun anInAppControllerSeeksAndSkipsWithTheCommandsReported() {
        play("np3", listOf("podcast/ep1.wav", "podcast/ep2.wav"), TRACKS).assertOk()
        val events = collect("np3")
        awaitEvent(events) { it.int("kind") == 2L && it.int("state") == 3L }
        val token = onMain { PamMediaSession.current()!!.token }
        val controller = MediaController.Builder(context, token).buildAsync().get(10, TimeUnit.SECONDS)
        try {
            onMain { controller.seekTo(2_500) }
            val seek = awaitEvent(events) { it.int("kind") == 7L }
            assertEquals(RemoteCommandPlayer.COMMAND_SEEK.toLong(), seek.int("command"))
            assertEquals(2_500L, seek.int("position"))
            assertTrue(onMain { AudioPlayers.get("np3")!!.position() } >= 2_400)

            onMain { controller.seekToNext() }
            val next = awaitEvent(events) { it.int("kind") == 7L }
            assertEquals(RemoteCommandPlayer.COMMAND_NEXT.toLong(), next.int("command"))
            assertEquals(1L, next.int("index"))
            waitUntil(5_000) { mediaNotificationTitle() == "Episode 2" }
        } finally {
            onMain { controller.release() }
        }
    }

    @Test
    fun withoutTheBackgroundOptionNowPlayingPlaysWithoutASession() {
        context.packageManager.setComponentEnabledSetting(service, PackageManager.COMPONENT_ENABLED_STATE_DISABLED, PackageManager.DONT_KILL_APP)
        assertFalse(PamMediaSession.available(context))
        play("np4", listOf("podcast/ep1.wav"), ONE_TRACK).assertOk()
        val events = collect("np4")
        awaitEvent(events) { it.int("kind") == 2L && it.int("state") == 3L }
        assertNull(onMain { PamMediaSession.current() })
        Thread.sleep(1_000)
        assertFalse(playbackServiceRunning())
        assertNull(mediaNotificationTitle())
    }

    /**
     * Acceptance 1 of #126: Home, screen off, two minutes, still playing, as a
     * mediaPlayback foreground service.
     */
    @Test
    fun playbackGoesOnForTwoMinutesWithTheAppInTheBackgroundAndTheScreenOff() {
        val dir = File(context.filesDir, "pam-files/podcast")
        wav(File(dir, "long.wav"), 150_000, rate = 8_000)
        play("bg", listOf("podcast/long.wav"), JSONArray().put(JSONObject().put("title", "Long episode")).toString()).assertOk()
        val events = collect("bg")
        awaitEvent(events) { it.int("kind") == 2L && it.int("state") == 3L }
        waitUntil(10_000) { playbackServiceForeground() }

        shell("input keyevent KEYCODE_HOME")
        shell("input keyevent KEYCODE_SLEEP")
        val start = onMain { AudioPlayers.get("bg")!!.position() }
        Thread.sleep(120_000)
        val process = ActivityManager.RunningAppProcessInfo()
        ActivityManager.getMyMemoryState(process)
        val importance = process.importance
        val player = AudioPlayers.get("bg")!!
        assertTrue("still playing after 2 min", onMain { player.isPlaying() })
        val played = onMain { player.position() } - start
        assertTrue("played ${played}ms in 2 min", played in 115_000..125_000)
        assertTrue("process importance $importance", importance <= ActivityManager.RunningAppProcessInfo.IMPORTANCE_FOREGROUND_SERVICE)
        assertTrue(playbackServiceForeground())
        assertTrue(events.none { it.int("kind") == 7L })
    }

    // region helpers

    private data class Result(val ok: Boolean, val message: String) {
        fun assertOk() = assertTrue("play failed: $message", ok)
    }

    private fun play(id: String, sources: List<String>, tracksJson: String? = null): Result {
        val values = mutableMapOf(
            "playerId" to WireValue.Text(id),
            "sourcesJson" to WireValue.Text(JSONArray(sources).toString()),
            "progressInterval" to WireValue.Integer(250),
        )
        if (tracksJson != null) values["tracksJson"] = WireValue.Text(tracksJson)
        val latch = CountDownLatch(1)
        val result = AtomicReference<Result>()
        module.invoke("play", WireMap.encode(values), ModuleCompletion { status, payload ->
            result.set(Result(status == ModuleResultStatus.SUCCESS, String(payload)))
            latch.countDown()
        })
        assertTrue("play timed out", latch.await(10, TimeUnit.SECONDS))
        return result.get()
    }

    private fun collect(id: String): LinkedBlockingQueue<Map<String, WireValue>> {
        val queue = LinkedBlockingQueue<Map<String, WireValue>>()
        fun arm() {
            module.invoke("next", WireMap.encode(mapOf("playerId" to WireValue.Text(id))), ModuleCompletion { status, payload ->
                if (status == ModuleResultStatus.SUCCESS) {
                    queue.put(WireMap.decode(payload))
                    arm()
                }
            })
        }
        arm()
        return queue
    }

    private fun awaitEvent(queue: LinkedBlockingQueue<Map<String, WireValue>>, predicate: (Map<String, WireValue>) -> Boolean): Map<String, WireValue> {
        val deadline = System.currentTimeMillis() + 10_000
        while (true) {
            val event = queue.poll((deadline - System.currentTimeMillis()).coerceAtLeast(1), TimeUnit.MILLISECONDS)
            assertNotNull("event not received", event)
            if (predicate(event!!)) return event
        }
    }

    /** The first event of each kind, in whatever order they come. */
    private fun awaitEvents(
        queue: LinkedBlockingQueue<Map<String, WireValue>>,
        first: (Map<String, WireValue>) -> Boolean,
        second: (Map<String, WireValue>) -> Boolean,
    ): Pair<Map<String, WireValue>, Map<String, WireValue>> {
        val deadline = System.currentTimeMillis() + 10_000
        var a: Map<String, WireValue>? = null
        var b: Map<String, WireValue>? = null
        while (true) {
            val foundA = a
            val foundB = b
            if (foundA != null && foundB != null) return foundA to foundB
            val event = queue.poll((deadline - System.currentTimeMillis()).coerceAtLeast(1), TimeUnit.MILLISECONDS)
                ?: throw AssertionError("event not received (first: ${foundA != null}, second: ${foundB != null})")
            if (foundA == null && first(event)) a = event else if (foundB == null && second(event)) b = event
        }
    }

    private fun Map<String, WireValue>.int(key: String) = (this[key] as WireValue.Integer).value

    @Suppress("DEPRECATION") // still returns the caller's own services
    private fun playbackService(): ActivityManager.RunningServiceInfo? =
        context.getSystemService(ActivityManager::class.java).getRunningServices(Int.MAX_VALUE).firstOrNull { it.service == service }

    private fun playbackServiceRunning(): Boolean = playbackService() != null

    private fun playbackServiceForeground(): Boolean = playbackService()?.foreground == true

    private fun mediaNotificationTitle(): String? = context.getSystemService(NotificationManager::class.java).activeNotifications
        .map { it.notification }
        .firstOrNull { it.extras.containsKey(Notification.EXTRA_MEDIA_SESSION) }
        ?.extras?.getCharSequence(Notification.EXTRA_TITLE)?.toString()

    private fun shell(command: String) {
        instrumentation.uiAutomation.executeShellCommand(command).close()
    }

    private fun waitUntil(timeoutMillis: Long, condition: () -> Boolean) {
        val deadline = System.currentTimeMillis() + timeoutMillis
        while (System.currentTimeMillis() < deadline && !condition()) Thread.sleep(50)
        assertTrue("Condition not met within ${timeoutMillis}ms", condition())
    }

    private fun <T> onMain(block: () -> T): T {
        val result = AtomicReference<T>()
        val latch = CountDownLatch(1)
        Handler(Looper.getMainLooper()).post {
            result.set(block())
            latch.countDown()
        }
        assertTrue(latch.await(5, TimeUnit.SECONDS))
        return result.get()
    }

    private fun wav(file: File, millis: Int, rate: Int = 16_000) {
        val samples = (rate.toLong() * millis / 1000).toInt()
        val data = ByteBuffer.allocate(samples * 2).order(ByteOrder.LITTLE_ENDIAN)
        repeat(samples) { data.putShort((sin(2 * PI * 440 * it / rate) * 8_000).toInt().toShort()) }
        val header = ByteBuffer.allocate(44).order(ByteOrder.LITTLE_ENDIAN).apply {
            put("RIFF".toByteArray()); putInt(36 + samples * 2); put("WAVE".toByteArray())
            put("fmt ".toByteArray()); putInt(16); putShort(1); putShort(1); putInt(rate); putInt(rate * 2); putShort(2); putShort(16)
            put("data".toByteArray()); putInt(samples * 2)
        }
        file.writeBytes(header.array() + data.array())
    }

    // endregion

    private companion object {
        val TRACKS: String = JSONArray()
            .put(JSONObject().put("title", "Episode 1").put("artist", "The Show").put("album", "Season 2"))
            .put(JSONObject().put("title", "Episode 2").put("artist", "The Show"))
            .toString()

        /** One source takes at most one track entry ("Provide between 1 and 1 tracks"). */
        val ONE_TRACK: String = JSONArray()
            .put(JSONObject().put("title", "Episode 1").put("artist", "The Show").put("album", "Season 2"))
            .toString()
    }
}
