<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Kunci pembanding nama wilayah/kelompok: tanpa huruf besar-kecil, spasi, dan
 * tanda baca. "Kampung KB Berseri" = "KAMPUNG KB BERSERI"; "Kec. Andir" = "ANDIR".
 */
final class NameKey
{
    public static function of(?string $value): string
    {
        return Str::of((string) $value)->ascii()->lower()
            ->replaceMatches('/^(kec|kel|kecamatan|kelurahan)\.?\s+/', '')
            ->replaceMatches('/[^a-z0-9]/', '')
            ->toString();
    }
}
