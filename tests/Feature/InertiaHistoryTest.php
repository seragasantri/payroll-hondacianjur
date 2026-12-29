<?php

use App\Models\User;
use Spatie\Permission\Models\Role;

// Tombol Back di browser memulihkan halaman dari riwayat tanpa bertanya ke server. Riwayat
// dienkripsi lalu dihapus setiap kali ada penyimpanan, sehingga halaman edit yang dibuka lewat
// Back dimuat ulang dari server dan tidak menampilkan (lalu menyimpan ulang) data lama.
test('riwayat browser dienkripsi dan dihapus setelah menyimpan', function () {
    $this->withoutVite();
    Role::create(['name' => 'Super Admin']);
    $admin = User::factory()->create();
    $admin->assignRole('Super Admin');

    $halamanInput = '/payroll/create?bulan=2026-09&status=Pegawai%20Tetap';

    $this->actingAs($admin)->get($halamanInput)->assertOk()->assertInertia(function ($page) {
        expect($page->toArray()['encryptHistory'])->toBeTrue()
            ->and($page->toArray()['clearHistory'])->toBeFalse();
    });

    $this->actingAs($admin)
        ->put('/payroll/2026-09', ['status' => 'Pegawai Tetap', 'payroll' => []])
        ->assertRedirect(route('payroll.index'));

    $this->actingAs($admin)->get($halamanInput)->assertOk()->assertInertia(function ($page) {
        expect($page->toArray()['encryptHistory'])->toBeTrue()
            ->and($page->toArray()['clearHistory'])->toBeTrue();
    });

    // Hanya sekali, setelah penyimpanan itu
    $this->actingAs($admin)->get($halamanInput)->assertOk()->assertInertia(function ($page) {
        expect($page->toArray()['clearHistory'])->toBeFalse();
    });
});
