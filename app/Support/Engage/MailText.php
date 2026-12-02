<?php

namespace App\Support\Engage;

/**
 * User-typed text (an engagement title, a person's name) goes into mail that is written in markdown and sent from the
 * platform's own address to people outside the company. Without this, a title like "[Re-verify](https://evil.example)"
 * would arrive as a real link in a genuine mail (EA-8, N-S3).
 */
final class MailText
{
    public static function plain(?string $text): string
    {
        $text = preg_replace('/[\r\n]+/', ' ', (string) $text) ?? '';

        return preg_replace_callback('/[\\\\`*_{}\\[\\]()<>#+!|~]/', fn (array $m) => '\\'.$m[0], $text) ?? '';
    }
}
