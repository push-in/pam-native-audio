# PAM Native Audio: playback guide

> Moved out of the README; nothing was removed.

## Play a voice note

```php
use Pam\Native\Audio\{AudioPlayer, AudioRoute, PlaybackProgress, PlaybackRate, PlaybackState};

$player = AudioPlayer::make('voice/8f1c.m4a')           // sandbox-relative path or https URL
    ->rate(PlaybackRate::X1_5)
    ->route(AudioRoute::Auto)
    ->progressInterval(250)
    ->onProgress(function (PlaybackProgress $p): void { $this->position = $p->positionMillis; })
    ->onStateChange(function (PlaybackState $s): void { $this->playing = $s === PlaybackState::Playing; })
    ->onEnd(function (): void { $this->position = 0; })
    ->onError(function (string $message): void { $this->error = $message; })
    ->play();

AudioPlayer::current()?->pause();
AudioPlayer::current()?->resume();
AudioPlayer::current()?->seek(12_000);
AudioPlayer::current()?->rate(AudioPlayer::current()->playbackRate()->nextVoiceNoteRate()); // 1× → 1.5× → 2×
AudioPlayer::stopAll();
```

Event handlers run on the PHP worker; writing component properties from them
re-renders only that component (PAM Native 1.2.1+ memoization).

`AudioPlayer` is a `Pam\Native\Disposable` handle. A component field that holds
one counts only by presence in the state snapshot: progress ticks, state
changes and swapping one player for another don't render the component
(setting the field to or from `null` still does). PAM Native 1.54.8 and
older compare the player by identity instead: ticks don't render there
either, but a swap does. What the template shows comes from the
fields the callbacks above write (`$this->position`, `$this->playing`), never
from `$this->player->progress()` read during render, which would show a stale
value.

## Auto-advance through consecutive voice notes

```php
AudioPlayer::make($notes[$i]->path)
    ->queue(...array_map(fn ($n) => $n->path, array_slice($notes, $i + 1)))
    ->onItemChange(fn (int $index, string $source) => $this->highlight($i + $index))
    ->onEnd(fn () => $this->highlight(null))
    ->play();
```

The queue advances natively. `onItemChange` reports the new index (relative to
the first source) and `onEnd` fires once, after the last item.

## A real example: Zé Chat

Zé Chat keeps one app-wide player for voice notes. Tapping a bubble queues the
following received voice notes of the same conversation, the speed is
remembered across notes, and a spinner appears only if the note is still
preparing after 300 ms:

```php
use Pam\Native\Audio\{AudioPlayer, AudioRoute, PlaybackProgress, PlaybackRate, PlaybackState};

final class VoiceNotePlayback
{
    private static ?AudioPlayer $player = null;
    private static PlaybackRate $rate = PlaybackRate::X1;

    public static function start(string $source, array $following, int $startAtMs = 0): void
    {
        self::$player?->stop();
        try {
            self::$player = AudioPlayer::make($source)
                ->queue(...$following)                 // the next notes play without PHP
                ->rate(self::$rate)
                ->route(AudioRoute::Auto)              // earpiece at the ear
                ->progressInterval(250)
                ->startAt($startAtMs)                  // tap on the waveform before playing
                ->onProgress(static fn (PlaybackProgress $p, AudioPlayer $player) => self::progressed($player, $p))
                ->onStateChange(static fn (PlaybackState $s, AudioPlayer $player) => self::stateChanged($player, $s))
                ->onItemChange(static fn (int $index, string $_source, AudioPlayer $player) => self::moveTo($player, $index))
                ->onEnd(static fn (AudioPlayer $player) => self::finished($player))
                ->onError(static function (string $message, AudioPlayer $player): void {
                    // A live rate change rejected while the note is preparing is not a playback failure.
                    if (!str_starts_with($message, 'setRate:')) {
                        self::failed($player);
                    }
                });
            self::$player->play();
        } catch (Throwable) {
            self::failed(self::$player);
        }
    }

    public static function cycleRate(): void
    {
        self::$rate = self::$rate->nextVoiceNoteRate();
        if (self::$player !== null && !self::$player->isStopped()) {
            self::$player->rate(self::$rate);          // applied live
        }
    }
}
```

Handlers compare the `AudioPlayer` argument with the current player so late
events of a replaced player are ignored. A runnable minimal app is in
[`example/`](../example).

## Background playback

Podcasts, music, lessons and meditation keep playing with the screen off and
show their track and controls on the lock screen. Two steps:

1. **Enable it for the app** in `pam-native.json`, then rebuild:

   ```json
   {
       "plugins": {
           "audio": { "backgroundPlayback": true }
       }
   }
   ```

   This adds a `mediaPlayback` foreground service with `FOREGROUND_SERVICE` and
   `FOREGROUND_SERVICE_MEDIA_PLAYBACK` on Android and the `audio` background mode
   on iOS. Apps that leave it off get none of them, so a chat app that only plays
   voice notes does not have to file the Play Console foreground-service
   declaration. An app that enables it does: choose "Media playback" there.

2. **Give the player its track details** with `nowPlaying()`:

   ```php
   use Pam\Native\Audio\{AudioPlayer, RemoteCommand, TrackMetadata};

   AudioPlayer::make('https://cdn.example.com/show/41.mp3')
       ->queue('https://cdn.example.com/show/42.mp3')
       ->nowPlaying(
           new TrackMetadata('Episode 41', artist: 'The Show', artwork: 'https://cdn.example.com/show/cover.jpg'),
           new TrackMetadata('Episode 42', artist: 'The Show', artwork: 'https://cdn.example.com/show/cover.jpg'),
       )
       ->onRemoteCommand(function (RemoteCommand $command, int $positionMillis): void {
           // Already applied natively; keep your own state in sync.
           $this->paused = $command === RemoteCommand::Pause;
       })
       ->play();
   ```

Only a player with `nowPlaying()` becomes the media session player. Voice notes
without it behave as before: one tap plays, and nothing appears on the lock
screen. Starting a new player stops the previous one and replaces the lock
screen entry.

What each platform does:

| | Android | iOS |
| --- | --- | --- |
| Keeps playing | Media3 `MediaSessionService` in the foreground while playing | `audio` background mode, `AVAudioSession` `.playback` |
| Shows | Media notification and lock screen (title, artist, album, artwork, position) | Lock screen and Control Center (same fields, queue position) |
| Controls | Play, pause, seek, next, previous from the notification, lock screen, headsets, Bluetooth and cars | Play, pause, toggle, scrub, next, previous |
| Who may control | The app, System UI and trusted system controllers (Android Auto, Automotive); other apps are refused | The system |

The native player applies each command at once, even while PHP is busy, and
`onRemoteCommand` reports it afterwards. Previous restarts the item after 3 s and
otherwise goes back one item, like Media3. The media notification is exempt from
the Android 13 notification permission.

Not included: a playlist managed by the plugin, Android Auto browsing and
CarPlay. `pam-native-video` players are not covered.

## Limits and troubleshooting

- **Nothing plays from a recording:** pass the sandbox-relative path, not an
  absolute path or `file://` URI.
- **State and progress never arrive (0.2.0):** upgrade to 0.2.1; the event
  long-poll now starts only after `play` succeeds.
- **Playback stops in the background:** enable `plugins.audio.backgroundPlayback`
  and call `nowPlaying()` on the player (see [Background playback](#background-playback)).
  Without both, iOS suspends the app and Android may stop it. The native log
  says `nowPlaying() needs plugins.audio.backgroundPlayback` when only the second is there.
- **The earpiece never engages:** `AudioRoute::Auto` needs a proximity sensor
  and is ignored while a headset is connected; force `AudioRoute::Earpiece` to test.
- **iOS validation:** the iOS implementation mirrors the Android suite
  (`ios/Tests/AudioPlayerTests.swift`) but has not been validated on a device yet.
