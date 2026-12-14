# PAM Native Audio: API reference

> Moved out of the README; nothing was removed.

## API reference

All classes live in `Pam\Native\Audio`.

### `AudioPlayer`

One player is current at a time: `play()` on a new player stops the previous one.

| Method | Description |
| --- | --- |
| `make(string $source, ?string $id = null): self` | Creates a player. `$id` matches `[A-Za-z0-9_-]{1,64}` (random `ap-…` by default). |
| `current(): ?self` | The playing (or paused) player, if any. |
| `stopAll(): void` | Stops the current player. |
| `queue(string ...$sources): self` | Appends sources; at most 200 in total. Before `play()`. |
| `rate(PlaybackRate $rate): self` | Speed, pitch preserved. Applied live when playing. |
| `route(AudioRoute $route): self` | Output route. Applied live when playing. |
| `volume(float $volume): self` | Clamped to 0–1. Applied live when playing. |
| `startAt(int $millis): self` | Start position of the first item. Before `play()`. |
| `progressInterval(int $millis): self` | Progress event interval, clamped to 50–5000 ms (default 250). Before `play()`. |
| `nowPlaying(TrackMetadata ...$tracks): self` | Track details for the lock screen, the media notification (Android) and Control Center (iOS), one per queued source in order; items past the last one show none. Makes this player the app's media session player, which keeps playing in the background. Needs [background playback](guide.md#background-playback) enabled; without it the player plays as before and the native side logs a warning. Before `play()`; `play()` throws when there are more tracks than sources. |
| `onProgress(Closure(PlaybackProgress, AudioPlayer))` | Coalesced native ticker. It pauses while the app is in the background (Android: no started activity; iOS: after `didEnterBackground`) and one fresh progress event arrives on return. Playback itself only goes on in the background for a `nowPlaying()` player with background playback enabled: iOS suspends any other player, and Android may stop a process that has no foreground service. |
| `onRemoteCommand(Closure(RemoteCommand, int, AudioPlayer))` | A control used outside the app (lock screen, notification, Control Center, headset, car), reported after the native player applied it; the `int` is the position in ms (the seek target for `Seek`). Only for a `nowPlaying()` player. |
| `onStateChange(Closure(PlaybackState, AudioPlayer))` | State transitions. |
| `onItemChange(Closure(int, string, AudioPlayer))` | Queue index and source. |
| `onRouteChange(Closure(AudioRoute, AudioPlayer))` | `Speaker`/`Earpiece` switches. |
| `onEnd(Closure(AudioPlayer))` | Once, after the last item. The player is then stopped. |
| `onError(Closure(string, AudioPlayer))` | Playback failures and rejected commands (`"pause: …"`, `"setRate: …"`). |
| `play(): self` | Starts playback (or resumes a started player). |
| `pause()`, `resume()`, `toggle()`: `self` | `toggle()` pauses when `Playing`, resumes otherwise. |
| `seek(int $millis): self` | Seeks the current item. |
| `skipTo(int $index): self` | Jumps to a queue item. |
| `stop(): void` | Stops and releases the native player; idempotent. |
| `dispose(): void`, `disposed(): bool` | `Pam\Native\Disposable`: `dispose()` is `stop()`, `disposed()` is `isStopped()`. Pass the player to a component's `own()` to stop it on unmount. |
| `state(): PlaybackState`, `progress(): ?PlaybackProgress`, `index(): int` | Last known values. |
| `currentSource(): string`, `sources(): list<string>`, `tracks(): list<TrackMetadata>`, `playbackRate(): PlaybackRate`, `isStopped(): bool` | Inspection. |
| `$id` | Readonly player id. |
| `MODULE` | `'audio-player'`. |

`dispatch()` is `@internal`.

### `PlaybackProgress` (readonly)

`positionMillis`, `durationMillis` (0 until known), `bufferedMillis`, `index`,
`fraction(): float` (0–1).

### `TrackMetadata` (readonly)

`new TrackMetadata(string $title, ?string $artist = null, ?string $album = null, ?string $artwork = null)`.
Text fields are non-empty UTF-8 of at most 512 bytes. `$artwork` follows the
[source rules](platform-notes.md#sources) (an https URL or a sandbox-relative image path); it is
loaded once per player and capped at 5 MiB on iOS.

### Enums (int-backed)

| Enum | Cases |
| --- | --- |
| `PlaybackState` | `Idle = 1`, `Buffering = 2`, `Playing = 3`, `Paused = 4`, `Ended = 5`, `Failed = 6` |
| `PlaybackRate` | `X0_5 = 1`, `X0_75 = 2`, `X1 = 3`, `X1_25 = 4`, `X1_5 = 5`, `X1_75 = 6`, `X2 = 7`; `factor(): float`, `nextVoiceNoteRate(): self` (1× → 1.5× → 2× → 1×) |
| `AudioRoute` | `Auto = 1` (proximity), `Speaker = 2`, `Earpiece = 3` |
| `RemoteCommand` | `Play = 1`, `Pause = 2`, `Next = 3`, `Previous = 4` (restarts the item after 3 s, otherwise goes back one), `Seek = 5` |
| `AudioEventKind` | `Progress = 1`, `State = 2`, `ItemChanged = 3`, `Ended = 4`, `Failure = 5`, `Route = 6`, `RemoteCommand = 7` (wire events) |

### Errors

- `InvalidArgumentException`: invalid id, a source that is neither an https URL
  nor a safe relative path, more than 200 queued items, `skipTo()` out of range,
  invalid `TrackMetadata`, `nowPlaying()` without tracks or with more tracks
  than sources.
- `LogicException`: `queue()`, `startAt()` or `progressInterval()` after
  `play()` ("Configure the queue before play()"); `pause()`, `resume()`,
  `seek()`, `skipTo()`, `rate()`/`route()`/`volume()` commands on a player that
  is not started or already stopped ("The player is not playing"); `play()` on
  a stopped player ("create a new one").
- Native failures (unreadable file, network error, decoder error, "Player … not
  found") arrive through `onError()` and set the state to `Failed`.

## AudioRecorder

`AudioRecorder::start()`, `stop()`, `cancel()`, `discard($uri)` and
`watch(Closure(AudioRecordingProgress) $callback, int $intervalMs = 100, ?Closure(string) $failure = null, ?Closure(?AudioRecording) $interrupted = null)`.

While recording the plugin holds transient audio focus (Android) or the
active `AVAudioSession` (iOS). When the system interrupts the recording (an
incoming call, another app taking the microphone), the recorder stops and
keeps the partial file: `$interrupted` receives it (`null` when it was too
short to keep) and the watch ends. Until the next `start()`, `stop()` returns
that partial recording and `cancel()` deletes it, so an app that missed the
callback still ends the recording as a preview.
