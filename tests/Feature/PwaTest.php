<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** PWA: portal "Buruan SAE" dan aplikasi "Buruan SAE Petugas". */
class PwaTest extends TestCase
{
    use RefreshDatabase;

    public function test_portal_manifest(): void
    {
        $response = $this->get('/manifest.webmanifest')->assertOk()
            ->assertHeader('Content-Type', 'application/manifest+json');
        $manifest = json_decode($response->getContent(), true);

        $this->assertSame('Buruan SAE', $manifest['short_name']);
        $this->assertSame(route('home'), $manifest['start_url']);
        $this->assertSame('standalone', $manifest['display']);
        $this->assertSame(['192x192', '512x512'], collect($manifest['icons'])->where('purpose', 'maskable')->pluck('sizes')->values()->all());
        foreach ($manifest['icons'] as $icon) {
            $this->assertFileExists(public_path(str_replace(asset(''), '', $icon['src'])));
        }
    }

    public function test_staff_manifest_is_public_and_opens_the_dashboard(): void
    {
        $manifest = json_decode($this->get('/admin/manifest.webmanifest')->assertOk()->getContent(), true);

        $this->assertSame('Buruan SAE Petugas', $manifest['name']);
        $this->assertSame(route('admin.dashboard'), $manifest['start_url']);
        $this->assertSame(url('/admin'), $manifest['scope']);
        foreach ($manifest['icons'] as $icon) {
            $this->assertFileExists(public_path(str_replace(asset(''), '', $icon['src'])));
        }
    }

    public function test_pages_link_their_manifest_and_service_worker(): void
    {
        $this->get('/')->assertOk()
            ->assertSee('<link rel="manifest" href="'.route('manifest.portal').'">', false)
            ->assertSee('<meta name="service-worker" content="'.asset('sw.js').'">', false);

        $this->get('/admin/masuk')->assertOk()
            ->assertSee('<link rel="manifest" href="'.route('manifest.staff').'">', false);

        $this->actingAs(User::factory()->create());
        $this->get('/admin')->assertOk()
            ->assertSee('<link rel="manifest" href="'.route('manifest.staff').'">', false)
            ->assertSee('Pasang aplikasi Buruan SAE Petugas');
    }

    public function test_service_worker_and_offline_page_exist(): void
    {
        $sw = file_get_contents(public_path('sw.js'));
        $this->assertStringContainsString("'offline.html'", $sw);
        $this->assertStringContainsString("request.mode === 'navigate'", $sw, 'Halaman selalu dari server, offline.html bila gagal.');
        $this->assertStringContainsString("request.method !== 'GET'", $sw, 'Form tidak disentuh service worker.');

        $offline = file_get_contents(public_path('offline.html'));
        $this->assertStringContainsString('Anda sedang offline', $offline);
        $this->assertStringContainsString('src="data:image/png;base64,', $offline, 'Gambar ikut di dalam file: tampil di alamat halaman yang gagal dibuka.');
    }
}
