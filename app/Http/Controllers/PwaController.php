<?php

namespace App\Http\Controllers;

use App\Models\Body;
use App\Support\BodyHost;
use App\Support\Sector;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * The console as an app (PWA), as PosInnova does it: installed on a phone,
 * tablet or computer it opens in its own window with its own icon. Each body
 * installs as itself: on its own address (or with ?b={name} on the main one)
 * its name, its colour and its crest as the app icon (made square here;
 * initials on its colour when it has no crest). Without a body: the console's
 * own name and initials.
 *
 * The service worker (public/sw.js) keeps nothing private: every page goes to
 * the server as usual, and only when the connection is gone does a page open
 * as the offline page instead of the browser's error.
 */
class PwaController extends Controller
{
    public const SIZES = [180, 192, 512];

    /** The key of the console's own icon, when no body is named. */
    public const CONSOLE = 'console';

    public function manifest(Request $request)
    {
        $host = BodyHost::body($request);
        $body = $host ?? $this->body((string) $request->query('b'));
        $key = $body ? $this->key($body) : self::CONSOLE;
        $name = $body?->name ?? console_name();
        $short = mb_strlen($name) <= 14 ? $name : (Str::before($name, ' ') ?: Str::limit($name, 12, ''));

        $icons = [];
        foreach ([192, 512] as $size) {
            $src = route('pwa.icon', [$key, $size]);
            $icons[] = ['src' => $src, 'sizes' => "{$size}x{$size}", 'type' => 'image/png', 'purpose' => 'any'];
            $icons[] = ['src' => $src.'?mask=1', 'sizes' => "{$size}x{$size}", 'type' => 'image/png', 'purpose' => 'maskable'];
        }

        $data = [
            'id' => url('/').'/?app='.$key,
            'name' => $name,
            'short_name' => $short,
            'description' => $body ? match (Sector::ofBody($body)) {
                Sector::BUSINESS => __(':name: its branches side by side, in one console.', ['name' => $body->name]),
                Sector::HEALTH => __(':name: its health facilities\' reports, in one console.', ['name' => $body->name]),
                Sector::SCHOOLS => __(':name: its schools\' reports, in one console.', ['name' => $body->name]),
                default => __(':name: its schools\' and health facilities\' reports, in one console.', ['name' => $body->name]),
            } : console_name(),
            // On the body's own address its home; on the main address its own sign-in page.
            'start_url' => ($body && ! $host ? url('b/'.$key) : url('/').'/').'?source=app',
            'scope' => url('/').'/',
            'display' => 'standalone',
            'display_override' => ['standalone', 'minimal-ui'],
            'theme_color' => $this->colour($body),
            'background_color' => '#f4f6f9',
            'lang' => str_replace('_', '-', app()->getLocale()),
            'icons' => $icons,
        ];

        return response()->json($data, 200, ['Content-Type' => 'application/manifest+json', 'Cache-Control' => 'public, max-age=3600'],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** The app icon: the body's crest on a square (room left for round masks), or initials on its colour. */
    public function icon(Request $request, string $key, int $size)
    {
        abort_unless(in_array($size, self::SIZES, true), 404);
        $mask = $request->boolean('mask');
        $body = $key === self::CONSOLE ? null : $this->body($key);
        abort_if($key !== self::CONSOLE && ! $body, 404);

        $logo = $body?->logo_path ? storage_path('app/public/'.$body->logo_path) : null;
        $logo = $logo && is_file($logo) ? $logo : null;
        $colour = $this->colour($body);
        $name = $body?->name ?? console_name();
        $version = md5(($logo ? $body->logo_path.filemtime($logo) : 'initials').'|'.$name.'|'.$colour.'|v1');

        $dir = storage_path('app/pwa-icons');
        $kind = $size.($mask ? 'm' : '');
        $file = $dir.'/'.($body?->id ?? 0).'-'.$kind.'-'.$version.'.png';

        if (! is_file($file)) {
            if (! is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            foreach (glob($dir.'/'.($body?->id ?? 0).'-'.$kind.'-*.png') ?: [] as $old) {
                @unlink($old);
            }
            $png = $logo ? $this->logoIcon($logo, $size, $mask ? 0.72 : 0.9) : null;
            $png = $png ?: $this->initialsIcon($name, $colour, $size);
            abort_unless($png, 404);
            file_put_contents($file, $png);
        }

        return response()->file($file, ['Content-Type' => 'image/png', 'Cache-Control' => 'public, max-age=86400']);
    }

    /** Shown by the service worker when there is no connection. */
    public function offline()
    {
        return response()->view('pwa.offline')->header('Cache-Control', 'no-store');
    }

    private function body(string $name): ?Body
    {
        $name = trim($name);

        return $name === '' || ! preg_match('/^[A-Za-z0-9-]+$/', $name) ? null : BodyHost::byName($name);
    }

    /** The name a body goes by in an address: its sub-address label, else its slug. */
    private function key(Body $body): string
    {
        return (string) ($body->subdomain ?: $body->slug);
    }

    private function colour(?Body $body): string
    {
        $colour = $body?->accent() ?? (string) config('platform.accent', '#1f3a5f');

        return preg_match('/^#[0-9a-fA-F]{6}$/', $colour) ? $colour : '#1f3a5f';
    }

    private function logoIcon(string $path, int $size, float $fill): ?string
    {
        $src = @imagecreatefromstring((string) @file_get_contents($path));
        if (! $src) {
            return null;
        }
        // The empty margin around the crest is cut, so the crest itself fills the icon.
        foreach ([IMG_CROP_TRANSPARENT, IMG_CROP_WHITE] as $mode) {
            $cut = @imagecropauto($src, $mode);
            if ($cut && imagesx($cut) > 8 && imagesy($cut) > 8) {
                $src = $cut;
            }
        }
        $img = imagecreatetruecolor($size, $size);
        // The square takes the crest's own light background, so no box shows; white otherwise.
        $c = imagecolorsforindex($src, imagecolorat($src, 0, 0));
        $light = $c['alpha'] < 64 && $c['red'] + $c['green'] + $c['blue'] > 690;
        imagefill($img, 0, 0, $light ? imagecolorallocate($img, $c['red'], $c['green'], $c['blue']) : imagecolorallocate($img, 255, 255, 255));
        $w = imagesx($src);
        $h = imagesy($src);
        $box = (int) round($size * $fill);
        $scale = min($box / $w, $box / $h);
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));
        imagealphablending($img, true);
        imagecopyresampled($img, $src, (int) (($size - $nw) / 2), (int) (($size - $nh) / 2), 0, 0, $nw, $nh, $w, $h);
        ob_start();
        imagepng($img, null, 9);
        $out = ob_get_clean();

        return $out ?: null;
    }

    private function initialsIcon(string $name, string $hex, int $size): ?string
    {
        $font = base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSans-Bold.ttf');
        if (! is_file($font) || ! function_exists('imagettftext')) {
            return null;
        }
        $img = imagecreatetruecolor($size, $size);
        [$r, $g, $b] = sscanf(ltrim($hex, '#'), '%02x%02x%02x');
        imagefill($img, 0, 0, imagecolorallocate($img, $r, $g, $b));
        $text = self::initials($name);
        $pt = $size * (mb_strlen($text) > 1 ? 0.30 : 0.38);
        $bb = imagettfbbox($pt, 0, $font, $text);
        $tw = $bb[2] - $bb[0];
        $th = $bb[1] - $bb[7];
        imagettftext($img, $pt, 0, (int) (($size - $tw) / 2 - $bb[0]), (int) (($size + $th) / 2 - $bb[1]), imagecolorallocate($img, 255, 255, 255), $font, $text);
        ob_start();
        imagepng($img, null, 9);
        $out = ob_get_clean();

        return $out ?: null;
    }

    /** "Archdiocese of Bamenda Health Services" → "AB": the first two capitalised words. */
    public static function initials(string $name): string
    {
        $words = array_filter(preg_split('/\s+/u', trim($name)) ?: [], fn ($w) => preg_match('/^\p{Lu}/u', $w));

        return mb_strtoupper(implode('', array_map(fn ($w) => mb_substr($w, 0, 1), array_slice(array_values($words), 0, 2)))) ?: 'E';
    }
}
