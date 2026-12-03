<?php

namespace App\Services\Look;

use Illuminate\Support\Facades\Storage;

/**
 * Menu pictures sent by the Back Office. They are stored as files named by their content hash (so a picture is kept once however many
 * buttons use it) and served by this POS itself, so the till keeps showing them with no network.
 */
final class MenuImages
{
    private const DIR = 'menu_images';

    public static function valid(string $sha): bool
    {
        return (bool) preg_match('/^[a-f0-9]{40}$/', $sha);
    }

    /** Saves a data-URI picture under its hash. Returns false when it is not a safe small jpeg/png/webp or its hash does not match. */
    public static function storeDataUri(string $sha, string $uri): bool
    {
        if (! self::valid($sha) || ! preg_match('#^data:image/(jpeg|png|webp);base64,([A-Za-z0-9+/=]+)$#', $uri, $m) || strlen($uri) > 400000) {
            return false;
        }
        $bytes = base64_decode($m[2], true);
        if ($bytes === false || $bytes === '' || sha1($bytes) !== $sha) {
            return false;
        }
        $info = @getimagesizefromstring($bytes);
        if (! $info || ! in_array($info['mime'] ?? '', ['image/jpeg', 'image/png', 'image/webp'], true)) {
            return false;
        }
        if (! Storage::disk('local')->exists(self::DIR.'/'.$sha)) {
            Storage::disk('local')->put(self::DIR.'/'.$sha, $bytes);
        }

        return true;
    }

    public static function exists(string $sha): bool
    {
        return self::valid($sha) && Storage::disk('local')->exists(self::DIR.'/'.$sha);
    }

    /** @return array{0: string, 1: string}|null [bytes, mime] */
    public static function read(string $sha): ?array
    {
        if (! self::exists($sha)) {
            return null;
        }
        $bytes = (string) Storage::disk('local')->get(self::DIR.'/'.$sha);
        $mime = (string) (@getimagesizefromstring($bytes)['mime'] ?? 'image/jpeg');

        return [$bytes, $mime];
    }

    public static function url(?string $sha): ?string
    {
        return $sha && self::exists($sha) ? '/media/menu/'.$sha : null;
    }

    /** Removes pictures no category or item refers to any more. @param list<string> $keep */
    public static function prune(array $keep): void
    {
        $keep = array_flip($keep);
        foreach (Storage::disk('local')->files(self::DIR) as $f) {
            if (! isset($keep[basename($f)])) {
                Storage::disk('local')->delete($f);
            }
        }
    }
}
