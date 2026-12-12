# PAM Native Audio: install and platform notes

> Moved out of the README; nothing was removed.
>
> Version ranges and permissions below are from the 0.2 README; the current values (PAM Native `>=1.46.0 <2.0.0`, `RECORD_AUDIO`, `NSMicrophoneUsageDescription`) are in the README, taken from `pam-native.plugin.json`.

## Install

```bash
pam composer require pushinbr/pam-native-audio
pam doctor --fix
```

The package is a PAM Native plugin discovered from Composer; nothing is added
to `pam-native.json`. It requires `pushinbr/pam-native` `>=1.0.35 <2.0.0` and
PHP 8.5.

### Android

Merged permissions: `INTERNET`, `ACCESS_NETWORK_STATE` (remote sources),
`MODIFY_AUDIO_SETTINGS` (communication mode for the earpiece) and `WAKE_LOCK`
(proximity screen-off). No runtime permission is needed. Dependencies:
`androidx.media3:media3-exoplayer`, `media3-datasource`, `media3-database` and
`media3-session` `1.10.1`. The player requests transient audio focus, pauses when focus is lost
and when headphones are unplugged ("becoming noisy"). With background playback
enabled (`plugins.audio.backgroundPlayback`, see the [guide](guide.md#background-playback)),
the app also gets `FOREGROUND_SERVICE`, `FOREGROUND_SERVICE_MEDIA_PLAYBACK` and the
exported `dev.pam.audio.PamAudioPlaybackService` (`mediaPlayback`), which accepts
controllers from the app itself, System UI and trusted system apps only. Remote audio is cached in
`cacheDir/pam-audio-cache` (64 MiB LRU).

### iOS

Frameworks `AVFoundation` and `CoreMedia`; no Info.plist keys and no usage
strings. The speaker route uses the `playback` category with the `spokenAudio`
mode; the earpiece route uses `playAndRecord` with `voiceChat` and enables
`UIDevice` proximity monitoring (the screen turns off at the ear). Playback
pauses on interruptions (a phone call) and when headphones are unplugged.

Background playback is opt-in (`plugins.audio.backgroundPlayback`, see the
[guide](guide.md#background-playback)): it adds the `audio` background mode, and
a `nowPlaying()` player then keeps playing in the background with Now Playing
(`MPNowPlayingInfoCenter`) and remote commands (`MPRemoteCommandCenter`) from the
`MediaPlayer` framework. Without it iOS suspends playback when the app goes to
the background, unless another plugin (for example `pam-native-calls`) declares
the mode.

### Sources

A source is either an `http(s)://` URL (≤ 4096 bytes) or a path **relative to
the PAM file sandbox** (≤ 1024 bytes, no leading `/`, no `..`, no `\`, no
scheme): `filesDir/pam-files` on Android, `Application Support/pam-files` on
iOS — the same space as `FileReference::$path`, the core `AudioRecorder` and
`pam-native-media`. A recorder `file://…/pam-files/voice/1.m4a` URI must be
reduced to `voice/1.m4a` before playing it.
