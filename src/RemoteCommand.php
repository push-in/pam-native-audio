<?php

declare(strict_types=1);

namespace Pam\Native\Audio;

/**
 * A control pressed outside the app: the lock screen, the media notification,
 * Control Center, a headset or a car. The native player has already applied
 * it when PHP hears about it (the session drives the player directly, so the
 * control works while PHP is busy or the app is in the background).
 */
enum RemoteCommand: int
{
    case Play = 1;
    case Pause = 2;
    case Next = 3;
    case Previous = 4;
    case Seek = 5;
}
