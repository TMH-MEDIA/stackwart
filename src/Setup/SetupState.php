<?php

declare(strict_types=1);

namespace App\Setup;

use App\Storage\SettingsRepository;

/**
 * Whether the setup assistant starts by itself after the login.
 *
 * A fresh installation: yes. One that somebody set up by hand before there was
 * an assistant (an Ollama model list, a notification channel, an n8n address
 * or a default policy is saved): no - it counts as set up. Once the assistant
 * was entered and something was saved in it, it comes back until it is finished
 * or dismissed.
 */
final class SetupState
{
    public static function isDone(SettingsRepository $settings): bool
    {
        return $settings->setupDone() !== null;
    }

    public static function shouldAutoStart(SettingsRepository $settings): bool
    {
        if (self::isDone($settings)) {
            return false;
        }
        if ($settings->setupStarted()) {
            return true;
        }

        foreach (SettingsRepository::SETUP_SIGNS as $key) {
            if ($settings->isStored($key)) {
                return false; // already set up by hand
            }
        }

        return true;
    }
}
