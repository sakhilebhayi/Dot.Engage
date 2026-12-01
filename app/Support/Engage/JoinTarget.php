<?php

namespace App\Support\Engage;

use App\Models\Engagement;

/**
 * Where an outside party lands after entering their code. The emailed link carries `to`, which is either one of the
 * named places ('sign', 'signing', 'meeting:<room key>') or 'path:' plus a path inside this one engagement, optionally
 * with a #fragment. Anything else, including another engagement or another site, falls back to the agreement page.
 */
final class JoinTarget
{
    public static function fromUrl(string $url, Engagement $engagement): string
    {
        $path = (string) (parse_url($url, PHP_URL_PATH) ?? '');
        $fragment = (string) (parse_url($url, PHP_URL_FRAGMENT) ?? '');
        if ($path === route('engagements.sign', $engagement, false)) {
            return 'sign';
        }
        if (preg_match('#^/meetings/([A-Za-z0-9]{16,64})/?$#', $path, $m)) {
            return 'meeting:'.$m[1];
        }

        return 'path:'.$path.($fragment !== '' ? '#'.$fragment : '');
    }

    public static function resolve(mixed $to, Engagement $engagement): string
    {
        if (is_string($to) && str_starts_with($to, 'meeting:') && preg_match('/^[A-Za-z0-9]{16,64}$/', substr($to, 8))) {
            return route('meetings.room', substr($to, 8));
        }
        if (is_string($to) && str_starts_with($to, 'path:')) {
            [$path, $fragment] = array_pad(explode('#', substr($to, 5), 2), 2, '');
            $base = '/e/'.$engagement->reference;
            if (($path === $base || preg_match('#^'.preg_quote($base, '#').'/[A-Za-z0-9/_-]*$#', $path)) && ! str_contains($path, '//')
                && ($fragment === '' || preg_match('/^[A-Za-z0-9_-]{1,64}$/', $fragment))) {
                return url($path).($fragment !== '' ? '#'.$fragment : '');
            }
        }

        return route($to === 'sign' ? 'engagements.sign' : ($to === 'signing' ? 'engagements.signing' : 'engagements.show'), $engagement);
    }
}
