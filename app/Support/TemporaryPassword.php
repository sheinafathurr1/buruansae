<?php

namespace App\Support;

/**
 * Kata sandi sementara yang mudah dibaca & diketik di ponsel: kata pendek
 * tentang kebun + 4 angka, mis. "kebun4821". Unik per akun dan memenuhi
 * aturan kata sandi (min. 8 karakter, huruf & angka). Wajib diganti saat
 * pertama masuk (users.must_change_password).
 */
final class TemporaryPassword
{
    /** Huruf kecil semua, tanpa huruf yang mudah tertukar dengan angka. */
    public const WORDS = ['kebun', 'panen', 'tanam', 'sayur', 'benih', 'bibit', 'pupuk', 'bunga', 'subur', 'hijau', 'segar', 'cabai'];

    public static function generate(): string
    {
        return self::WORDS[random_int(0, count(self::WORDS) - 1)].random_int(1000, 9999);
    }
}
