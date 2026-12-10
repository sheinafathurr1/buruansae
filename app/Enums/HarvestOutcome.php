<?php

namespace App\Enums;

/** Kondisi satu kali panen (harvests.outcome) dan ringkasannya per siklus (productions.harvest_outcome). */
enum HarvestOutcome: string
{
    case Normal = 'normal';
    case PartialLoss = 'partial_loss';
    case TotalLoss = 'total_loss';

    public function label(): string
    {
        return match ($this) {
            self::Normal => 'Normal',
            self::PartialLoss => 'Gagal sebagian',
            self::TotalLoss => 'Gagal total',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Normal => 'Hasil bisa dimanfaatkan seperti biasa.',
            self::PartialLoss => 'Sebagian hasil rusak atau hilang, jadi berkurang dari perkiraan.',
            self::TotalLoss => 'Tidak ada hasil yang bisa dimanfaatkan.',
        };
    }

    public function isLoss(): bool
    {
        return $this !== self::Normal;
    }
}
