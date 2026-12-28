<?php

use App\Models\Employee;
use App\Models\PayrollDetail;
use App\Models\Payrolls;
use App\Models\Tunjangan;
use App\Models\User;
use App\Services\EmployeeServices;

beforeEach(function () {
    foreach ([
        1 => ['BPJS Kesehatan', 4, 1],
        2 => ['JHT', 3.7, 2],
        3 => ['JKK', 0.24, 0],
        4 => ['JKM', 0.3, 0],
        5 => ['Pensiun', 2, 1],
    ] as $id => [$jenis, $perusahaan, $karyawan]) {
        Tunjangan::forceCreate([
            'id' => $id,
            'jenis_tunjangan' => $jenis,
            'perusahaan' => $perusahaan,
            'karyawan' => $karyawan,
            'total' => $perusahaan + $karyawan,
        ]);
    }

    $bpjsSemua = [
        'tunjangan_bpjs_kes' => true,
        'tunjangan_jht' => true,
        'tunjangan_jkk' => true,
        'tunjangan_jkm' => true,
        'tunjangan_pensiun' => true,
    ];

    $this->employee = Employee::create([
        'user_id' => User::factory()->create()->id,
        'nip' => '03020424513',
        'nik' => '1234567890',
        'jenis_kelamin' => 'laki-laki',
        'nama' => 'MUHAMMAD ANDRE RIYANTO',
        'status_pegawai' => 'Pegawai Tetap',
        'tanggal_mulai_kerja' => '2024-04-01',
        'ptkp' => 'TK/0',
        'gaji_pokok' => 1600000,
        ...$bpjsSemua,
    ]);

    // Nominal sama dengan slip September Muh Andre yang salah (gaji diterima 436.000)
    $tunjanganLain = json_encode([
        '1' => ['perusahaan' => 64000, 'karyawan' => 16000],
        '2' => ['perusahaan' => 59200, 'karyawan' => 32000],
        '3' => ['perusahaan' => 3840, 'karyawan' => 0],
        '4' => ['perusahaan' => 4800, 'karyawan' => 0],
        '5' => ['perusahaan' => 32000, 'karyawan' => 16000],
    ]);

    $this->makeDetail = function (string $bulan, string $status) use ($tunjanganLain) {
        $payroll = Payrolls::create(['bulan' => $bulan, 'status_pegawai' => 'Pegawai Tetap', 'status' => $status]);

        return PayrollDetail::create([
            'payroll_id' => $payroll->id,
            'employee_id' => $this->employee->id,
            'hari_kerja' => 22,
            'hari_masuk' => 22,
            'jam_terlambat' => 0,
            'gaji_pokok' => 1600000,
            'tunjangan_jabatan' => 0,
            'insentif' => 450000,
            'kasbon' => 1550000,
            'tunjangan_lain' => $tunjanganLain,
            'potongan_tidak_masuk' => 0,
            'potongan_terlambat' => 0,
            'potongan_lain' => 0,
        ]);
    };

    $this->updateEmployee = fn (array $checkbox) => (new EmployeeServices())->update(
        $this->employee->id,
        ['bpjs_ketenagakerjaan' => false, 'via_bca' => false, ...$checkbox],
    );
});

test('mematikan checkbox BPJS membersihkan tunjangan di payroll draft', function () {
    $draft = ($this->makeDetail)('2026-09', 'draft');
    expect((float) $draft->gaji_bersih)->toBe(436000.0);

    ($this->updateEmployee)([]);

    $draft->refresh();
    expect(json_decode($draft->tunjangan_lain, true))->toBe([])
        ->and((float) $draft->total_gaji)->toBe(2050000.0)
        ->and((float) $draft->total_potongan)->toBe(1550000.0)
        ->and((float) $draft->gaji_bersih)->toBe(500000.0);
});

test('payroll published tidak ikut berubah', function () {
    $published = ($this->makeDetail)('2026-08', 'published');
    $before = $published->tunjangan_lain;

    ($this->updateEmployee)([]);

    $published->refresh();
    expect($published->tunjangan_lain)->toBe($before)
        ->and((float) $published->gaji_bersih)->toBe(436000.0);
});

test('simpan payroll dari halaman input yang basi tidak menulis ulang BPJS', function () {
    $draft = ($this->makeDetail)('2026-09', 'draft');
    ($this->updateEmployee)([]);

    // Browser masih memegang BPJS dari sebelum checkbox dimatikan (kasus Barna)
    $admin = User::factory()->create();
    Spatie\Permission\Models\Role::create(['name' => 'Super Admin']);
    $admin->assignRole('Super Admin');

    $this->actingAs($admin)->put('/payroll/2026-09', [
        'status' => 'Pegawai Tetap',
        'payroll' => [
            $this->employee->id => [
                'hari_kerja' => 22,
                'hari_masuk' => 22,
                'gaji_pokok' => 1600000,
                'insentif' => 450000,
                'kasbon' => 1550000,
                'tunjangan' => [
                    ['id' => 1, 'perusahaan' => 64000, 'karyawan' => 16000],
                    ['id' => 2, 'perusahaan' => 59200, 'karyawan' => 32000],
                    ['id' => 3, 'perusahaan' => 3840, 'karyawan' => 0],
                    ['id' => 4, 'perusahaan' => 4800, 'karyawan' => 0],
                    ['id' => 5, 'perusahaan' => 32000, 'karyawan' => 16000],
                ],
            ],
        ],
    ])->assertRedirect(route('payroll.index'));

    $draft->refresh();
    expect(json_decode($draft->tunjangan_lain, true))->toBe([])
        ->and((float) $draft->gaji_bersih)->toBe(500000.0);
});

test('hanya tunjangan yang dicentang yang tersisa di draft', function () {
    $draft = ($this->makeDetail)('2026-09', 'draft');

    ($this->updateEmployee)(['tunjangan_bpjs_kes' => true]);

    $draft->refresh();
    expect(array_keys(json_decode($draft->tunjangan_lain, true)))->toBe([1])
        ->and((float) $draft->gaji_bersih)->toBe(500000.0 - 16000);
});

test('nilai BPJS hasil edit manual tidak hilang saat checkbox lain diubah', function () {
    $draft = ($this->makeDetail)('2026-09', 'draft');
    $tunjangan = json_decode($draft->tunjangan_lain, true);
    $tunjangan['1']['perusahaan'] = 70000;
    $draft->update(['tunjangan_lain' => json_encode($tunjangan)]);

    // JHT dimatikan, BPJS Kesehatan tetap dicentang
    ($this->updateEmployee)([
        'tunjangan_bpjs_kes' => true,
        'tunjangan_jkk' => true,
        'tunjangan_jkm' => true,
        'tunjangan_pensiun' => true,
    ]);

    $draft->refresh();
    $tunjangan = json_decode($draft->tunjangan_lain, true);
    expect(array_keys($tunjangan))->toBe([1, 3, 4, 5])
        ->and((float) $tunjangan['1']['perusahaan'])->toBe(70000.0);
});

test('nilai BPJS yang diedit lalu disimpan tetap muncul saat halaman input dibuka lagi', function () {
    $this->withoutVite();
    ($this->makeDetail)('2026-09', 'draft');

    $admin = User::factory()->create();
    Spatie\Permission\Models\Role::create(['name' => 'Super Admin']);
    $admin->assignRole('Super Admin');

    // BPJS Kesehatan perusahaan diedit dari 64.000 (4% x 1,6 jt) menjadi 70.000
    $this->actingAs($admin)->put('/payroll/2026-09', [
        'status' => 'Pegawai Tetap',
        'payroll' => [
            $this->employee->id => [
                'hari_kerja' => 22,
                'hari_masuk' => 22,
                'gaji_pokok' => 1600000,
                'tunjangan' => [
                    ['id' => 1, 'perusahaan' => 70000, 'karyawan' => 16000],
                    ['id' => 2, 'perusahaan' => 59200, 'karyawan' => 32000],
                ],
            ],
        ],
    ])->assertRedirect(route('payroll.index'));

    $this->actingAs($admin)
        ->get('/payroll/create?bulan=2026-09&status=Pegawai%20Tetap')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('payroll/create')
            ->where('employees.0.tunjangan.0.jenis', 'BPJS Kesehatan')
            ->where('employees.0.tunjangan.0.perusahaan', fn ($value) => (float) $value === 70000.0)
            // Belum pernah disimpan untuk bulan ini: tetap dari persentase (0,24% x 1,6 jt)
            ->where('employees.0.tunjangan.1.jenis', 'JKK')
            ->where('employees.0.tunjangan.1.perusahaan', fn ($value) => (float) $value === 3840.0)
        );
});

test('porsi karyawan BPJS yang diedit ikut tersimpan dan mengubah gaji bersih', function () {
    $this->withoutVite();
    $draft = ($this->makeDetail)('2026-09', 'draft');
    expect((float) $draft->gaji_bersih)->toBe(436000.0);

    $admin = User::factory()->create();
    Spatie\Permission\Models\Role::create(['name' => 'Super Admin']);
    $admin->assignRole('Super Admin');

    // BPJS Kesehatan dihitung dari UMK, bukan gaji pokok: karyawan 16.000 -> 33.786
    $this->actingAs($admin)->put('/payroll/2026-09', [
        'status' => 'Pegawai Tetap',
        'payroll' => [
            $this->employee->id => [
                'hari_kerja' => 22,
                'hari_masuk' => 22,
                'gaji_pokok' => 1600000,
                'insentif' => 450000,
                'kasbon' => 1550000,
                'tunjangan' => [
                    ['id' => 1, 'perusahaan' => 135145, 'karyawan' => 33786],
                    ['id' => 2, 'perusahaan' => 59200, 'karyawan' => 32000],
                    ['id' => 3, 'perusahaan' => 3840, 'karyawan' => 0],
                    ['id' => 4, 'perusahaan' => 4800, 'karyawan' => 0],
                    ['id' => 5, 'perusahaan' => 32000, 'karyawan' => 16000],
                ],
            ],
        ],
    ])->assertRedirect(route('payroll.index'));

    $draft->refresh();
    expect(json_decode($draft->tunjangan_lain, true)['1'])->toEqual(['perusahaan' => 135145, 'karyawan' => 33786])
        ->and((float) $draft->gaji_bersih)->toBe(436000.0 - (33786 - 16000) - (float) $draft->pph21_amount);

    $this->actingAs($admin)
        ->get('/payroll/2026-09/edit?status=Pegawai%20Tetap')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('payroll/create')
            ->where('employees.0.tunjangan.0.jenis', 'BPJS Kesehatan')
            ->where('employees.0.tunjangan.0.perusahaan', fn ($value) => (float) $value === 135145.0)
            ->where('employees.0.tunjangan.0.karyawan', fn ($value) => (float) $value === 33786.0)
        );
});

test('karyawan melihat nilai BPJS tersimpan di detail payroll, bukan hitungan persen', function () {
    $this->withoutVite();
    $published = ($this->makeDetail)('2026-08', 'published');
    $tunjangan = json_decode($published->tunjangan_lain, true);
    $tunjangan['1'] = ['perusahaan' => 135145, 'karyawan' => 33786];
    $published->update(['tunjangan_lain' => json_encode($tunjangan)]);

    Spatie\Permission\Models\Role::create(['name' => 'users']);
    $user = User::find($this->employee->user_id);
    $user->assignRole('users');

    $this->actingAs($user)
        ->get('/payroll/2026-08/detail?status=Pegawai%20Tetap')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('payroll/detail')
            ->has('employees', 1)
            ->where('employees.0.tunjangan.0.jenis', 'BPJS Kesehatan')
            ->where('employees.0.tunjangan.0.perusahaan', fn ($value) => (float) $value === 135145.0)
            ->where('employees.0.tunjangan.0.karyawan', fn ($value) => (float) $value === 33786.0)
        );
});
