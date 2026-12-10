<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;

/**
 * Web app manifest (PWA). Dua aplikasi yang bisa dipasang di ponsel:
 * portal publik "Buruan SAE" dan dashboard "Buruan SAE Petugas" yang langsung
 * membuka /admin. Dibuat lewat route (bukan file statis) agar alamatnya ikut
 * APP_URL/subfolder hosting dan dikirim dengan tipe application/manifest+json.
 */
class WebManifestController extends Controller
{
    public function portal(): JsonResponse
    {
        return $this->manifest([
            'id' => route('home'),
            'name' => 'Buruan SAE Kota Bandung',
            'short_name' => 'Buruan SAE',
            'description' => 'Data panen, penyaluran, dan sebaran kelompok Buruan SAE — DKPP Kota Bandung.',
            'start_url' => route('home'),
            'scope' => url('/').'/',
            'background_color' => '#fbfaf6',
            'theme_color' => '#16351f',
            'icons' => [
                $this->icon('images/brand/icon-192.png', 192, 'any'),
                $this->icon('images/brand/icon-512.png', 512, 'any'),
                $this->icon('images/brand/icon-maskable-192.png', 192, 'maskable'),
                $this->icon('images/brand/icon-maskable-512.png', 512, 'maskable'),
            ],
        ]);
    }

    public function staff(): JsonResponse
    {
        return $this->manifest([
            'id' => route('admin.dashboard'),
            'name' => 'Buruan SAE Petugas',
            'short_name' => 'SAE Petugas',
            'description' => 'Catat data tanam, panen, dan penyaluran kelompok binaan Buruan SAE.',
            'start_url' => route('admin.dashboard'),
            'scope' => url('/admin'),
            'background_color' => '#ffffff',
            'theme_color' => '#0a2918',
            'icons' => [
                $this->icon('images/brand/petugas-icon-192.png', 192, 'any'),
                $this->icon('images/brand/petugas-icon-512.png', 512, 'any'),
                $this->icon('images/brand/petugas-icon-192.png', 192, 'maskable'),
                $this->icon('images/brand/petugas-icon-512.png', 512, 'maskable'),
            ],
        ]);
    }

    private function manifest(array $data): JsonResponse
    {
        return response()->json(
            ['lang' => 'id', 'dir' => 'ltr', 'display' => 'standalone', 'orientation' => 'portrait'] + $data,
            headers: ['Content-Type' => 'application/manifest+json', 'Cache-Control' => 'public, max-age=3600'],
            options: JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }

    private function icon(string $path, int $size, string $purpose): array
    {
        return ['src' => asset($path), 'sizes' => "{$size}x{$size}", 'type' => 'image/png', 'purpose' => $purpose];
    }
}
