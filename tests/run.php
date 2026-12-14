<?php

declare(strict_types=1);

$packageAutoload = dirname(__DIR__).'/vendor/autoload.php';
if (is_file($packageAutoload)) {
    require $packageAutoload;
}
$roots = [
    'Pam\\Native\\Audio\\' => dirname(__DIR__).'/src/',
    'Pam\\Native\\Testing\\' => dirname(__DIR__, 2).'/pam-native-testing/src/',
    'Pam\\Native\\' => dirname(__DIR__, 2).'/../pam-native/packages/native/src/',
];
spl_autoload_register(static function (string $class) use ($roots): void {
    foreach ($roots as $prefix => $root) {
        if (str_starts_with($class, $prefix)) {
            $file = $root.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) {
                require $file;
            }

            return;
        }
    }
});

use Pam\Native\Audio\AudioEventKind;
use Pam\Native\Audio\AudioPlayer;
use Pam\Native\Audio\AudioRoute;
use Pam\Native\Audio\PlaybackProgress;
use Pam\Native\Audio\PlaybackRate;
use Pam\Native\Audio\PlaybackState;
use Pam\Native\Audio\RemoteCommand;
use Pam\Native\Audio\TrackMetadata;
use Pam\Native\Component;
use Pam\Native\Disposable;
use Pam\Native\Internal\ComponentLifecycle;
use Pam\Native\Internal\Wire;
use Pam\Native\Renderable;
use Pam\Native\Testing\DispatchMode;
use Pam\Native\Testing\FakeNativeModuleTransport;
use Pam\Native\Testing\NativeTestHarness;

$tests = [];
$test = static function (string $name, Closure $body) use (&$tests): void {
    $tests[$name] = $body;
};
$check = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
$throws = static function (string $class, Closure $body) use ($check): void {
    try {
        $body();
    } catch (Throwable $error) {
        $check($error instanceof $class, 'expected '.$class.', got '.$error::class);

        return;
    }
    throw new RuntimeException("expected {$class}");
};
$install = static function (string ...$extra): FakeNativeModuleTransport {
    AudioPlayer::current()?->stop();
    $transport = NativeTestHarness::install();
    foreach (['play', 'stop', 'pause', 'resume', 'seek', 'setRate', 'setRoute', 'skipTo', 'setVolume', ...$extra] as $method) {
        for ($i = 0; $i < 4; $i++) {
            $transport->succeed('audio-player', $method);
        }
    }

    return $transport;
};
$methods = static fn (FakeNativeModuleTransport $t): array => array_map(static fn ($c): string => $c->method, $t->calls());

$test('coded variants are sequential and rates map to factors', static function () use ($check): void {
    foreach ([PlaybackRate::cases(), AudioRoute::cases(), PlaybackState::cases(), AudioEventKind::cases(), RemoteCommand::cases()] as $cases) {
        $values = array_map(static fn ($case): int => $case->value, $cases);
        $check($values === range(1, count($values)), 'not sequential');
    }
    $check(PlaybackRate::X1_5->factor() === 1.5 && PlaybackRate::X0_5->factor() === 0.5, 'factors');
    $check(PlaybackRate::X1->nextVoiceNoteRate() === PlaybackRate::X1_5 && PlaybackRate::X2->nextVoiceNoteRate() === PlaybackRate::X1, 'voice note cycle');
});

$test('play sends the queue and configuration in one native call', static function () use ($install, $check): void {
    $transport = $install();
    $transport->succeed('audio-player', 'next', [], DispatchMode::Deferred);
    $player = AudioPlayer::make('voice/1.m4a', 'vn-1')->queue('voice/2.m4a', 'https://cdn.example.com/3.m4a')
        ->rate(PlaybackRate::X1_5)->route(AudioRoute::Auto)->volume(0.8)->startAt(1500)->progressInterval(100)->play();
    $payload = Wire::decodeMap($transport->calls()[0]->payload);
    $check(json_decode($payload['sourcesJson'], true) === ['voice/1.m4a', 'voice/2.m4a', 'https://cdn.example.com/3.m4a'], 'sources');
    $check($payload['rate'] === 1.5 && $payload['route'] === 1 && $payload['startAt'] === 1500 && $payload['progressInterval'] === 100, 'config');
    $check(abs($payload['volume'] - 0.8) < 0.0001, 'volume');
    $check(AudioPlayer::current() === $player && $transport->calls()[1]->method === 'next', 'current/next');
    $player->stop();
    NativeTestHarness::uninstall();
});

$test('events update state, progress, queue index and end', static function () use ($install, $check): void {
    $transport = $install();
    $transport->succeed('audio-player', 'next', ['kind' => 2, 'state' => 3], DispatchMode::Deferred)
        ->succeed('audio-player', 'next', ['kind' => 1, 'position' => 500, 'duration' => 2000, 'buffered' => 2000, 'index' => 0], DispatchMode::Deferred)
        ->succeed('audio-player', 'next', ['kind' => 3, 'index' => 1], DispatchMode::Deferred)
        ->succeed('audio-player', 'next', ['kind' => 6, 'route' => 3], DispatchMode::Deferred)
        ->succeed('audio-player', 'next', ['kind' => 4], DispatchMode::Deferred);
    $log = [];
    $player = AudioPlayer::make('voice/a.m4a')->queue('voice/b.m4a')
        ->onStateChange(static function (PlaybackState $state) use (&$log): void { $log[] = 'state:'.$state->name; })
        ->onProgress(static function (PlaybackProgress $p) use (&$log): void { $log[] = 'progress:'.$p->fraction(); })
        ->onItemChange(static function (int $index, string $source) use (&$log): void { $log[] = "item:{$index}:{$source}"; })
        ->onRouteChange(static function (AudioRoute $route) use (&$log): void { $log[] = 'route:'.$route->name; })
        ->onEnd(static function (AudioPlayer $p) use (&$log): void { $log[] = 'end'; })
        ->play();
    $transport->flush();
    $check($log === ['state:Playing', 'progress:0.25', 'item:1:voice/b.m4a', 'route:Earpiece', 'end'], implode(',', $log));
    $check($player->state() === PlaybackState::Ended && $player->isStopped() && AudioPlayer::current() === null, 'ended');
    $transport->assertCalled('audio-player', 'next', 5);
    NativeTestHarness::uninstall();
});

$test('nowPlaying sends one metadata object per track and stays off the wire without it', static function () use ($install, $check, $throws): void {
    $transport = $install();
    $transport->succeed('audio-player', 'next', [], DispatchMode::Deferred)->succeed('audio-player', 'next', [], DispatchMode::Deferred);
    $player = AudioPlayer::make('https://cdn.example.com/ep1.mp3')->queue('podcasts/ep2.mp3')
        ->nowPlaying(
            new TrackMetadata('Episode 1', 'The Show', 'Season 2', 'https://cdn.example.com/cover.jpg'),
            new TrackMetadata('Épisode 2 — «live»'),
        )->play();
    $payload = Wire::decodeMap($transport->calls()[0]->payload);
    $check(json_decode($payload['tracksJson'], true) === [
        ['title' => 'Episode 1', 'artist' => 'The Show', 'album' => 'Season 2', 'artwork' => 'https://cdn.example.com/cover.jpg'],
        ['title' => 'Épisode 2 — «live»'],
    ], $payload['tracksJson']);
    $check(str_contains($payload['tracksJson'], 'Épisode') && str_contains($payload['tracksJson'], 'cdn.example.com/cover'), 'unescaped UTF-8 and slashes');
    $check(count($player->tracks()) === 2, 'tracks()');
    $throws(LogicException::class, static fn () => $player->nowPlaying(new TrackMetadata('late')));
    $player->stop();
    AudioPlayer::make('voice/a.m4a')->play()->stop();
    $check(!array_key_exists('tracksJson', Wire::decodeMap($transport->calls()[3]->payload)), 'voice notes send no metadata');
    NativeTestHarness::uninstall();
});

$test('track metadata is validated before anything reaches the native side', static function () use ($throws, $check): void {
    foreach (['', '   ', str_repeat('a', 513), "\xC3\x28"] as $title) {
        $throws(InvalidArgumentException::class, static fn () => new TrackMetadata($title));
    }
    $throws(InvalidArgumentException::class, static fn () => new TrackMetadata('t', artist: ''));
    foreach (['/etc/passwd', '../cover.jpg', 'file:///cover.jpg', 'content://media/1'] as $artwork) {
        $throws(InvalidArgumentException::class, static fn () => new TrackMetadata('t', artwork: $artwork));
    }
    $check((new TrackMetadata('t', artwork: 'covers/1.jpg'))->toWire() === ['title' => 't', 'artwork' => 'covers/1.jpg'], 'sandbox artwork');
    $throws(InvalidArgumentException::class, static fn () => AudioPlayer::make('voice/a.m4a')->nowPlaying());
    $throws(InvalidArgumentException::class, static fn () => AudioPlayer::make('voice/a.m4a')->nowPlaying(new TrackMetadata('a'), new TrackMetadata('b'))->play());
});

$test('remote commands reach onRemoteCommand after the native player applied them', static function () use ($install, $check): void {
    $transport = $install();
    $transport->succeed('audio-player', 'next', ['kind' => 7, 'command' => 2], DispatchMode::Deferred)
        ->succeed('audio-player', 'next', ['kind' => 2, 'state' => 4], DispatchMode::Deferred)
        ->succeed('audio-player', 'next', ['kind' => 7, 'command' => 5, 'position' => 42_000], DispatchMode::Deferred)
        ->succeed('audio-player', 'next', ['kind' => 7, 'command' => 99], DispatchMode::Deferred)
        ->succeed('audio-player', 'next', ['kind' => 7, 'command' => 3, 'index' => 1], DispatchMode::Deferred)
        ->succeed('audio-player', 'next', [], DispatchMode::Deferred);
    $log = [];
    $player = AudioPlayer::make('podcasts/1.mp3')->queue('podcasts/2.mp3')->nowPlaying(new TrackMetadata('One'), new TrackMetadata('Two'))
        ->onRemoteCommand(static function (RemoteCommand $command, int $position, AudioPlayer $p) use (&$log): void { $log[] = "{$command->name}:{$position}:{$p->index()}"; })
        ->onStateChange(static function (PlaybackState $state) use (&$log): void { $log[] = 'state:'.$state->name; })
        ->play();
    $transport->flush();
    $check($log === ['Pause:0:0', 'state:Paused', 'Seek:42000:0', 'Next:0:1'], implode(',', $log));
    $check(!$player->isStopped() && $player->state() === PlaybackState::Paused, 'a remote pause leaves the player alive');
    $player->stop();
    NativeTestHarness::uninstall();
});

$test('controls address the live player and live rate changes apply', static function () use ($install, $methods, $check, $throws): void {
    $transport = $install();
    $transport->succeed('audio-player', 'next', [], DispatchMode::Deferred);
    $player = AudioPlayer::make('voice/a.m4a')->queue('voice/b.m4a')->play();
    $player->pause()->seek(1200)->rate(PlaybackRate::X2)->route(AudioRoute::Speaker)->skipTo(1)->resume();
    $check($methods($transport) === ['play', 'next', 'pause', 'seek', 'setRate', 'setRoute', 'skipTo', 'resume'], implode(',', $methods($transport)));
    $check(Wire::decodeMap($transport->calls()[4]->payload)['rate'] === 2.0, 'rate payload');
    $throws(InvalidArgumentException::class, static fn () => $player->skipTo(5));
    $throws(LogicException::class, static fn () => $player->queue('voice/c.m4a'));
    $player->stop();
    $throws(LogicException::class, static fn () => $player->pause());
    NativeTestHarness::uninstall();
});

$test('playing a new player stops the current one', static function () use ($install, $methods, $check): void {
    $transport = $install();
    $transport->succeed('audio-player', 'next', [], DispatchMode::Deferred)->succeed('audio-player', 'next', [], DispatchMode::Deferred);
    $first = AudioPlayer::make('voice/a.m4a')->play();
    $second = AudioPlayer::make('voice/b.m4a')->play();
    $check($first->isStopped() && AudioPlayer::current() === $second, 'not replaced');
    $check($methods($transport) === ['play', 'next', 'stop', 'play', 'next'], implode(',', $methods($transport)));
    AudioPlayer::stopAll();
    $check(AudioPlayer::current() === null, 'stopAll');
    NativeTestHarness::uninstall();
});

$test('failures surface through onError', static function () use ($check): void {
    AudioPlayer::current()?->stop();
    $transport = NativeTestHarness::install();
    // A failed `play` reports the error and never starts the event poll.
    $transport->fail('audio-player', 'play', 'boom')->succeed('audio-player', 'stop');
    $errors = [];
    $player = AudioPlayer::make('voice/a.m4a')->onError(static function (string $message) use (&$errors): void { $errors[] = $message; })->play();
    $check($errors === ['boom'] && $player->state() === PlaybackState::Failed, implode(',', $errors));
    $player->stop();
    NativeTestHarness::uninstall();
});

$test('event polling starts after play succeeds and surfaces source errors', static function () use ($check): void {
    AudioPlayer::current()?->stop();
    $transport = NativeTestHarness::install();
    $transport->succeed('audio-player', 'play')
        ->succeed('audio-player', 'next', ['kind' => 5, 'message' => 'Source error'], DispatchMode::Deferred)
        ->succeed('audio-player', 'next', [], DispatchMode::Deferred)->succeed('audio-player', 'stop');
    $errors = [];
    $player = AudioPlayer::make('voice/a.m4a')->onError(static function (string $message) use (&$errors): void { $errors[] = $message; })->play();
    $transport->flushOne();
    $check($errors === ['Source error'] && $player->state() === PlaybackState::Failed, implode(',', $errors));
    $player->stop();
    NativeTestHarness::uninstall();
});

$test('sources must be URLs or sandbox-relative paths', static function () use ($throws, $check): void {
    foreach (['', '/etc/passwd', '../x.m4a', 'a/../../x', 'file:///x', 'content://media/1', 'a\\b'] as $source) {
        $throws(InvalidArgumentException::class, static fn () => AudioPlayer::make($source));
    }
    $check(AudioPlayer::make('https://cdn.example.com/a.m4a')->sources() === ['https://cdn.example.com/a.m4a'], 'url');
    $throws(InvalidArgumentException::class, static fn () => AudioPlayer::make('voice/a.m4a', 'bad id'));
});

$test('manifest targets the PAM Native release composer requires (recorder plugin hooks) with ExoPlayer', static function () use ($check): void {
    $plugin = json_decode((string) file_get_contents(dirname(__DIR__).'/pam-native.plugin.json'), true, flags: JSON_THROW_ON_ERROR);
    $check((static function (array $range): bool {
        // The range follows composer.json's PAM Native requirement (^X.Y.Z):
        // a core bump updates both files and never this test.
        $composer = json_decode((string) file_get_contents(dirname(__DIR__).'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $required = ltrim((string) $composer['require']['pushinbr/pam-native'], '^');
        $minimum = (string) ($range['minimum'] ?? '');
        return preg_match('/^\d+\.\d+\.\d+$/', $minimum) === 1
            && version_compare($minimum, '1.0.35', '>=')
            && version_compare(preg_match('/^\d+\.\d+$/', $required) ? $required.'.0' : $required, $minimum, '==')
            && ($range['maximumExclusive'] ?? null) === '2.0.0';
    })($plugin['pamNative']), 'range');
    $check(in_array('android.permission.RECORD_AUDIO', $plugin['android']['permissions'], true), 'record audio');
    $check(array_column($plugin['modules'], 'name') === ['audio-player', 'audio-recorder'], 'modules');
    $check(in_array('androidx.media3:media3-exoplayer:1.10.1', $plugin['android']['dependencies'], true), 'exoplayer');
    $check(in_array('android.permission.WAKE_LOCK', $plugin['android']['permissions'], true), 'wake lock');
});

$test('background playback stays out of the base manifests and the opt-in fragments match the tested app', static function () use ($check): void {
    $root = dirname(__DIR__);
    $xml = static function (string $path): SimpleXMLElement {
        $document = simplexml_load_file($path);
        if ($document === false) {
            throw new RuntimeException("cannot parse {$path}");
        }
        $document->registerXPathNamespace('android', 'http://schemas.android.com/apk/res/android');

        return $document;
    };
    $permissions = static fn (SimpleXMLElement $m): array => array_map(static fn ($p): string => (string) $p->attributes('android', true)['name'], $m->xpath('/manifest/uses-permission'));
    $services = static fn (SimpleXMLElement $m): array => array_map(static fn ($s): string => $s->asXML(), $m->xpath('/manifest/application/service'));
    $plugin = json_decode((string) file_get_contents($root.'/pam-native.plugin.json'), true, flags: JSON_THROW_ON_ERROR);

    $base = $xml($root.'/'.$plugin['android']['manifest']);
    $check($services($base) === [], 'the base manifest declares no service');
    $fgs = ['android.permission.FOREGROUND_SERVICE', 'android.permission.FOREGROUND_SERVICE_MEDIA_PLAYBACK'];
    $check(array_intersect($fgs, [...$permissions($base), ...$plugin['android']['permissions']]) === [], 'no foreground-service permission without the opt-in');
    $check(!str_contains((string) file_get_contents($root.'/pam-native.plugin.json'), 'UIBackgroundModes') && !isset($plugin['ios']['infoPlist']), 'no iOS background mode without the opt-in');

    $optIn = $xml($root.'/android/src/background/AndroidManifest.xml');
    $check($permissions($optIn) === $fgs, 'opt-in permissions');
    [$service] = $optIn->xpath('/manifest/application/service');
    $attributes = $service->attributes('android', true);
    $check((string) $attributes['name'] === 'dev.pam.audio.PamAudioPlaybackService' && (string) $attributes['foregroundServiceType'] === 'mediaPlayback', 'mediaPlayback service');
    $check((string) $service->{'intent-filter'}->action->attributes('android', true)['name'] === 'androidx.media3.session.MediaSessionService', 'Media3 session action');
    $kotlin = (string) file_get_contents($root.'/android/src/main/kotlin/dev/pam/audio/PamMediaSession.kt');
    $check(str_contains($kotlin, 'class PamAudioPlaybackService : MediaSessionService()'), 'the declared class exists');

    $tested = $xml($root.'/android/src/androidTest/AndroidManifest.xml');
    $check($services($tested) === $services($optIn), 'the instrumented suite runs with the opt-in service as merged into an app');
    $check(array_values(array_intersect($permissions($tested), $fgs)) === $fgs, 'and with its permissions');

    $option = $plugin['options']['flags']['backgroundPlayback'] ?? [];
    $check(($plugin['options']['configKey'] ?? null) === 'audio', 'the option lives in plugins.audio');
    $check(($option['android']['manifest'] ?? null) === 'android/src/background/AndroidManifest.xml' && ($option['ios']['infoPlist'] ?? null) === 'ios/background/Info.plist', 'backgroundPlayback carries both fragments');

    $plist = (string) file_get_contents($root.'/ios/background/Info.plist');
    $check(preg_match('#<key>UIBackgroundModes</key>\s*<array>\s*<string>audio</string>\s*</array>#', $plist) === 1 && substr_count($plist, '<key>') === 1, 'Info.plist fragment adds only the audio background mode');
});

final class AudioSnapshotFixture extends Component
{
    public static int $renders = 0;
    private ?AudioPlayer $player = null;
    /** Read by render(); written only when $mirror is set. */
    private int $position = 0;

    public function __construct(private readonly bool $mirror)
    {
    }

    public function listen(AudioPlayer $player): AudioPlayer
    {
        $this->player = $player;
        if ($this->mirror) {
            $player->onProgress(function (PlaybackProgress $p): void { $this->position = $p->positionMillis; });
        }

        return $player;
    }

    public function render(): Renderable
    {
        self::$renders++;

        return Pam\Native\UI\Text::make("position-{$this->position}");
    }
}

$test('a component holding a player does not re-render on progress ticks', static function () use ($install, $check): void {
    $progress = static fn (int $position): array => ['kind' => 1, 'position' => $position, 'duration' => 2000, 'buffered' => 2000, 'index' => 0];
    $renderOnce = static function (Component $component): void {
        ComponentLifecycle::beginRender();
        $component->toElement();
        ComponentLifecycle::finishRender();
        ComponentLifecycle::commit();
    };
    foreach ([false, true] as $mirror) {
        $transport = $install();
        $transport->succeed('audio-player', 'next', $progress(250), DispatchMode::Deferred)
            ->succeed('audio-player', 'next', $progress(500), DispatchMode::Deferred)
            ->succeed('audio-player', 'next', [], DispatchMode::Deferred);
        $component = new AudioSnapshotFixture($mirror);
        $player = $component->listen(AudioPlayer::make('voice/a.m4a'));
        $check($player instanceof Disposable && !$player->disposed(), 'player is a live Disposable handle');
        $renderOnce($component);
        $player->play();
        $transport->flush();
        $check($player->progress()?->positionMillis === 500, 'progress stays readable from the player');
        $check(
            $component->__pamStateChanged() === $mirror,
            $mirror
                ? 'a field written by onProgress and read by the template must still render'
                : 'progress ticks inside a held player must not render the component',
        );
        $player->dispose();
        $check($player->disposed() && $player->isStopped() && AudioPlayer::current() === null, 'dispose() stops the player');
        $player->dispose();
        NativeTestHarness::uninstall();
    }
});

$failed = 0;
foreach ($tests as $name => $body) {
    try {
        $body();
        fwrite(STDOUT, "PASS {$name}\n");
    } catch (Throwable $error) {
        $failed++;
        fwrite(STDERR, "FAIL {$name}: {$error->getMessage()}\n");
    }
}
// Contracts moved from the PAM Native core in 1.46 run in their own process (own native-call harness).
passthru(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/recorder.php'), $movedContracts);
if ($movedContracts !== 0) {
    exit($movedContracts);
}
fwrite(STDOUT, count($tests)." tests, {$failed} failures\n");
exit($failed === 0 ? 0 : 1);
