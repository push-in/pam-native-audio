// Now Playing and remote-command contract of PamNowPlaying, built with
// ios/Sources/PamNowPlaying.swift and ios/Sources/AudioSandbox.swift into one
// binary and run on an iOS Simulator (`xcrun simctl spawn`). Exits non-zero
// on the first failed check.
import Foundation
import MediaPlayer
import UIKit

var failures = 0
func check(_ condition: @autoclosure () -> Bool, _ message: String, line: Int = #line) {
    if !condition() {
        failures += 1
        print("FAIL line \(line): \(message)")
    }
}

final class FakeOwner: NowPlayingOwner {
    var nowPlayingIndex = 0
    var nowPlayingCount = 2
    var nowPlayingPosition: Int64 = 1_500
    var nowPlayingDuration: Int64 = 90_000
    var nowPlayingRate: Float = 1.5
    var nowPlayingIsPlaying = true
    var received: [(PamNowPlaying.Command, Int64)] = []

    func remoteCommand(_ command: PamNowPlaying.Command, position: Int64) {
        received.append((command, position))
        switch command {
        case .pause: nowPlayingIsPlaying = false
        case .play: nowPlayingIsPlaying = true
        case .next: nowPlayingIndex += 1
        case .previous, .seek: nowPlayingPosition = position
        }
    }
}

func spin(_ seconds: TimeInterval = 0.05) {
    RunLoop.main.run(until: Date().addingTimeInterval(seconds))
}

let info = MPNowPlayingInfoCenter.default()
let commands = MPRemoteCommandCenter.shared()
var artworkLoads: [String] = []
let cover = UIGraphicsImageRenderer(size: CGSize(width: 4, height: 4)).image { context in
    UIColor.red.setFill()
    context.fill(CGRect(x: 0, y: 0, width: 4, height: 4))
}
let tracks = [
    TrackMetadata(title: "Episode 1", artist: "The Show", album: "Season 2", artwork: "https://cdn.example.com/cover.jpg"),
    TrackMetadata(title: "Épisode 2", artist: nil, album: nil, artwork: nil),
]

// 1. Without the audio background mode nothing is published.
// A fresh MPRemoteCommandCenter may report its commands enabled (it does
// on the iOS 26 Simulator); without a target the system routes nothing to
// the app, so the contract is that the opt-out attach registers nothing.
let disabled = PamNowPlaying(infoCenter: info, commandCenter: commands, backgroundModes: { ["voip"] }, loadArtwork: { _, done in done(cover) })
let enabledBefore = commands.playCommand.isEnabled
check(!disabled.attach(FakeOwner(), tracks: tracks), "attach without UIBackgroundModes audio")
check(info.nowPlayingInfo == nil, "no Now Playing without the opt-in")
check(!disabled.isAttached && disabled.handle(.play) == .noActionableNowPlayingItem, "no remote commands without the opt-in")
check(commands.playCommand.isEnabled == enabledBefore, "the opt-out attach leaves the command center alone")

// 2. With it, the first track, position, duration, rate and queue are shown.
let session = PamNowPlaying(infoCenter: info, commandCenter: commands, backgroundModes: { ["audio"] }, loadArtwork: { source, done in
    artworkLoads.append(source)
    DispatchQueue.global().async { done(cover) }
})
let owner = FakeOwner()
check(session.attach(owner, tracks: tracks), "attach with UIBackgroundModes audio")
var shown = info.nowPlayingInfo ?? [:]
check(shown[MPMediaItemPropertyTitle] as? String == "Episode 1", "title")
check(shown[MPMediaItemPropertyArtist] as? String == "The Show", "artist")
check(shown[MPMediaItemPropertyAlbumTitle] as? String == "Season 2", "album")
check((shown[MPMediaItemPropertyPlaybackDuration] as? Double) == 90, "duration in seconds")
check((shown[MPNowPlayingInfoPropertyElapsedPlaybackTime] as? Double) == 1.5, "elapsed in seconds")
check((shown[MPNowPlayingInfoPropertyPlaybackRate] as? Double) == 1.5, "rate while playing")
check((shown[MPNowPlayingInfoPropertyPlaybackQueueCount] as? Int) == 2, "queue count")
check(commands.playCommand.isEnabled && commands.pauseCommand.isEnabled && commands.changePlaybackPositionCommand.isEnabled, "commands enabled")
check(commands.nextTrackCommand.isEnabled, "next enabled before the last item")

// 3. Artwork loads once (play/pause/progress updates while it is in flight
// do not start more downloads) and then shows.
session.update()
session.update()
spin(0.2)
session.update()
shown = info.nowPlayingInfo ?? [:]
check(shown[MPMediaItemPropertyArtwork] is MPMediaItemArtwork, "artwork after loading")
check(artworkLoads == ["https://cdn.example.com/cover.jpg"], "artwork loaded once: \(artworkLoads)")

// 4. Remote commands reach the player, and Now Playing follows.
check(session.handle(.pause) == .success, "pause handled")
shown = info.nowPlayingInfo ?? [:]
check((shown[MPNowPlayingInfoPropertyPlaybackRate] as? Double) == 0, "rate 0 while paused")
check(session.handle(.seek, position: 42_000) == .success, "seek handled")
check((info.nowPlayingInfo?[MPNowPlayingInfoPropertyElapsedPlaybackTime] as? Double) == 42, "elapsed after seek")
check(session.handle(.next) == .success, "next handled")
shown = info.nowPlayingInfo ?? [:]
check(shown[MPMediaItemPropertyTitle] as? String == "Épisode 2", "second title after next")
check(shown[MPMediaItemPropertyArtist] == nil && shown[MPMediaItemPropertyArtwork] == nil, "no stale artist or artwork")
check(!commands.nextTrackCommand.isEnabled, "next disabled on the last item")
check(session.handle(.next) == .noSuchContent, "next past the end refused")
check(owner.received.map { $0.0 } == [.pause, .seek, .next], "commands forwarded: \(owner.received.map { $0.0 })")
check(owner.received[1].1 == 42_000, "seek position forwarded")

// 5. Another player takes over; the first one's detach is a no-op.
let second = FakeOwner()
check(session.attach(second, tracks: [TrackMetadata(title: "Voice", artist: nil, album: nil, artwork: nil)]), "second attach")
session.detach(owner)
check(info.nowPlayingInfo?[MPMediaItemPropertyTitle] as? String == "Voice", "stale detach ignored")
check(session.handle(.pause) == .success && owner.received.count == 3 && second.received.count == 1, "commands go to the new owner")

// 6. Detaching clears Now Playing and the commands.
session.detach(second)
check(info.nowPlayingInfo == nil, "Now Playing cleared")
check(!commands.playCommand.isEnabled && !commands.nextTrackCommand.isEnabled, "commands disabled")
check(session.handle(.play) == .noActionableNowPlayingItem, "no owner after detach")

// 7. Artwork paths stay inside the sandbox.
check((try? AudioSandbox.artwork("../../etc/hosts")) == nil, "artwork cannot escape pam-files")
check((try? AudioSandbox.artwork("covers/1.png"))?.path.hasSuffix("/pam-files/covers/1.png") == true, "sandbox artwork")

if failures > 0 {
    print("now playing: \(failures) failure(s)")
    exit(1)
}
print("now playing: all checks passed")
