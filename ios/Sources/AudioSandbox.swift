import Foundation

struct AudioError: LocalizedError {
    let message: String
    init(_ message: String) { self.message = message }
    var errorDescription: String? { message }
}

/// Where sources and artwork live: https URLs, or paths inside the PAM file
/// sandbox (`Application Support/pam-files`) that cannot escape it.
enum AudioSandbox {
    static func isRemote(_ source: String) -> Bool {
        let lowered = source.lowercased()
        return lowered.hasPrefix("http://") || lowered.hasPrefix("https://")
    }

    static func file(_ source: String) throws -> URL {
        let root = FileManager.default.urls(for: .applicationSupportDirectory, in: .userDomainMask)[0]
            .appendingPathComponent("pam-files").standardizedFileURL.resolvingSymlinksInPath()
        let file = root.appendingPathComponent(source).standardizedFileURL.resolvingSymlinksInPath()
        guard file.path.hasPrefix(root.path + "/") else { throw AudioError("Audio path escapes the sandbox") }
        return file
    }

    /// Track artwork: an https URL as is (never stored in the audio cache), or
    /// a file inside pam-files.
    static func artwork(_ source: String) throws -> URL {
        if isRemote(source) {
            guard let url = URL(string: source) else { throw AudioError("Invalid artwork \(source)") }
            return url
        }
        return try file(source)
    }
}
