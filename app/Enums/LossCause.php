<?php

namespace App\Enums;

/** Penyebab gagal panen (harvests.loss_cause). */
enum LossCause: string
{
    case Pest = 'pest';
    case Disease = 'disease';
    case Weather = 'weather';
    case Flood = 'flood';
    case Drought = 'drought';
    case Theft = 'theft';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Pest => 'Hama / hewan pengganggu',
            self::Disease => 'Penyakit',
            self::Weather => 'Cuaca ekstrem',
            self::Flood => 'Banjir / tergenang',
            self::Drought => 'Kekeringan / kurang air',
            self::Theft => 'Dicuri / dirusak',
            self::Other => 'Lainnya',
        };
    }

    /** Label pendek untuk ringkasan, mis. "hama". */
    public function shortLabel(): string
    {
        return match ($this) {
            self::Pest => 'hama',
            self::Disease => 'penyakit',
            self::Weather => 'cuaca ekstrem',
            self::Flood => 'banjir',
            self::Drought => 'kekeringan',
            self::Theft => 'dicuri/dirusak',
            self::Other => 'lainnya',
        };
    }
}
