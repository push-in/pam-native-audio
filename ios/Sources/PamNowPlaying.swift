import Foundation
import MediaPlayer
import UIKit

/// Lock screen and notification details of one queued item.
struct TrackMetadata: Equatable {
    let title: String
    let artist: String?
    let album: String?
    let artwork: String?
}

/// The player Now Playing and the remote commands act on (main thread).
protocol NowPlayingOwner: AnyObject {
    var nowPlayingIndex: Int { get }
    var nowPlayingCount: Int { get }
    var nowPlayingPosition: Int64 { get }
    var nowPlayingDuration: Int64 { get }
    var nowPlayingRate: Float { get }
    var nowPlayingIsPlaying: Bool { get }
    func remoteCommand(_ command: PamNowPlaying.Command, position: Int64)
}

/// Now Playing (lock screen, Control Center) and the remote commands for the
/// player PHP gave track metadata, at most one at a time.
///
/// Opt-in: active only when the app's Info.plist declares the `audio`
/// background mode (the `backgroundPlayback` option); without it the player
/// behaves as before and iOS suspends it in the background.
final class PamNowPlaying: @unchecked Sendable { // main thread only
    enum Command: Int64 {
        case play = 1
        case pause = 2
        case next = 3
        case previous = 4
        case seek = 5
    }

    static let shared = PamNowPlaying()

    /// Media3's `seekToPrevious` threshold: later than this restarts the item.
    static let restartThreshold: Int64 = 3_000

    private let infoCenter: MPNowPlayingInfoCenter
    private let commandCenter: MPRemoteCommandCenter
    private let backgroundModes: () -> [String]
    private let loadArtwork: (String, @escaping (UIImage?) -> Void) -> Void
    private weak var owner: NowPlayingOwner?
    private var tracks: [TrackMetadata] = []
    private var targets: [(MPRemoteCommand, Any)] = []
    private var artwork: (source: String, image: UIImage)?
    /// Artwork asked for once per source: loading or failed.
    private var requestedArtwork: Set<String> = []
    private var warned = false

    init(
        infoCenter: MPNowPlayingInfoCenter = .default(),
        commandCenter: MPRemoteCommandCenter = .shared(),
        backgroundModes: @escaping () -> [String] = { Bundle.main.object(forInfoDictionaryKey: "UIBackgroundModes") as? [String] ?? [] },
        loadArtwork: @escaping (String, @escaping (UIImage?) -> Void) -> Void = PamNowPlaying.loadArtwork
    ) {
        self.infoCenter = infoCenter
        self.commandCenter = commandCenter
        self.backgroundModes = backgroundModes
        self.loadArtwork = loadArtwork
    }

    var available: Bool { backgroundModes().contains("audio") }

    var isAttached: Bool { owner != nil }

    /// Takes Now Playing for [owner]; false (logged once) without the opt-in.
    @discardableResult
    func attach(_ owner: NowPlayingOwner, tracks: [TrackMetadata]) -> Bool {
        guard available else {
            if !warned {
                warned = true
                NSLog("[PamAudio] nowPlaying() needs plugins.audio.backgroundPlayback in pam-native.json; playing without Now Playing")
            }
            return false
        }
        detachCurrent()
        self.owner = owner
        self.tracks = tracks
        register()
        update()
        return true
    }

    func detach(_ owner: NowPlayingOwner) {
        guard self.owner === owner else { return }
        detachCurrent()
    }

    /// Refreshes title, artwork, position, duration and rate (item change,
    /// play/pause, seek). The system extrapolates the position in between.
    func update() {
        guard let owner else { return }
        let index = owner.nowPlayingIndex
        // Typed: inside an [String: Any] literal a bare 0 would be an Int.
        let rate: Double = owner.nowPlayingIsPlaying ? Double(owner.nowPlayingRate) : 0
        var info: [String: Any] = [
            MPNowPlayingInfoPropertyElapsedPlaybackTime: Double(owner.nowPlayingPosition) / 1_000,
            MPNowPlayingInfoPropertyPlaybackRate: rate,
            MPNowPlayingInfoPropertyDefaultPlaybackRate: Double(owner.nowPlayingRate),
            MPNowPlayingInfoPropertyPlaybackQueueIndex: index,
            MPNowPlayingInfoPropertyPlaybackQueueCount: owner.nowPlayingCount,
            MPNowPlayingInfoPropertyMediaType: MPNowPlayingInfoMediaType.audio.rawValue,
        ]
        if owner.nowPlayingDuration > 0 {
            info[MPMediaItemPropertyPlaybackDuration] = Double(owner.nowPlayingDuration) / 1_000
        }
        if tracks.indices.contains(index) {
            let track = tracks[index]
            info[MPMediaItemPropertyTitle] = track.title
            if let artist = track.artist { info[MPMediaItemPropertyArtist] = artist }
            if let album = track.album { info[MPMediaItemPropertyAlbumTitle] = album }
            if let source = track.artwork {
                if let artwork, artwork.source == source {
                    let image = artwork.image
                    info[MPMediaItemPropertyArtwork] = MPMediaItemArtwork(boundsSize: image.size) { _ in image }
                } else {
                    requestArtwork(source)
                }
            }
        }
        commandCenter.nextTrackCommand.isEnabled = index + 1 < owner.nowPlayingCount
        infoCenter.nowPlayingInfo = info
    }

    /// What a remote command does to the player, then reported to PHP.
    func handle(_ command: Command, position: Int64 = 0) -> MPRemoteCommandHandlerStatus {
        guard let owner else { return .noActionableNowPlayingItem }
        switch command {
        case .next where owner.nowPlayingIndex + 1 >= owner.nowPlayingCount:
            return .noSuchContent
        default:
            owner.remoteCommand(command, position: max(position, 0))
            update()
            return .success
        }
    }

    // MARK: Private

    private func register() {
        let pairs: [(MPRemoteCommand, (MPRemoteCommandEvent) -> MPRemoteCommandHandlerStatus)] = [
            (commandCenter.playCommand, { [weak self] _ in self?.handle(.play) ?? .commandFailed }),
            (commandCenter.pauseCommand, { [weak self] _ in self?.handle(.pause) ?? .commandFailed }),
            (commandCenter.togglePlayPauseCommand, { [weak self] _ in
                guard let self, let owner = self.owner else { return .commandFailed }
                return self.handle(owner.nowPlayingIsPlaying ? .pause : .play)
            }),
            (commandCenter.nextTrackCommand, { [weak self] _ in self?.handle(.next) ?? .commandFailed }),
            (commandCenter.previousTrackCommand, { [weak self] _ in self?.handle(.previous) ?? .commandFailed }),
            (commandCenter.changePlaybackPositionCommand, { [weak self] event in
                guard let event = event as? MPChangePlaybackPositionCommandEvent else { return .commandFailed }
                return self?.handle(.seek, position: Int64(event.positionTime * 1_000)) ?? .commandFailed
            }),
        ]
        for (command, handler) in pairs {
            command.isEnabled = true
            targets.append((command, command.addTarget(handler: handler)))
        }
    }

    private func detachCurrent() {
        for (command, target) in targets {
            command.removeTarget(target)
            command.isEnabled = false
        }
        targets = []
        owner = nil
        tracks = []
        requestedArtwork = []
        infoCenter.nowPlayingInfo = nil
    }

    private func requestArtwork(_ source: String) {
        guard requestedArtwork.insert(source).inserted else { return }
        loadArtwork(source) { [weak self] image in
            DispatchQueue.main.async {
                guard let self, let image, self.tracks.contains(where: { $0.artwork == source }) else { return }
                self.artwork = (source, image)
                self.update()
            }
        }
    }

    /// Artwork is at most 5 MiB: an https image or a sandbox-relative file.
    static func loadArtwork(_ source: String, completion: @escaping (UIImage?) -> Void) {
        let limit = 5 * 1024 * 1024
        guard let url = try? AudioSandbox.artwork(source) else {
            completion(nil)
            return
        }
        if url.isFileURL {
            let size = (try? url.resourceValues(forKeys: [.fileSizeKey]).fileSize) ?? .max
            completion(size <= limit ? UIImage(contentsOfFile: url.path) : nil)
            return
        }
        URLSession.shared.dataTask(with: URLRequest(url: url, timeoutInterval: 15)) { data, response, _ in
            guard let data, data.count <= limit,
                  (200..<300).contains((response as? HTTPURLResponse)?.statusCode ?? 0) else {
                completion(nil)
                return
            }
            completion(UIImage(data: data))
        }.resume()
    }
}
