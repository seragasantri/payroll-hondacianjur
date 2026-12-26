<?php

use App\Models\Employee;
use App\Models\PayrollDetail;
use App\Models\Payrolls;
use App\Models\Tunjangan;
use App\Models\User;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Tunjangan::forceCreate(['id' => 1, 'jenis_tunjangan' => 'BPJS Kesehatan', 'perusahaan' => 4, 'karyawan' => 1, 'total' => 5]);

    Role::create(['name' => 'Super Admin']);
    Role::create(['name' => 'users']);
    $this->admin = User::factory()->create();
    $this->admin->assignRole('Super Admin');

    $payroll = Payrolls::create(['bulan' => '2026-12', 'status_pegawai' => 'Pegawai Tetap', 'status' => 'draft']);

    $this->employees = collect(['BUDI', 'ANI', 'CITRA'])->map(function ($nama, $i) use ($payroll) {
        $employee = Employee::create([
            'user_id' => User::factory()->create()->id,
            'nip' => '0000'.$i,
            'nik' => '1234'.$i,
            'jenis_kelamin' => 'laki-laki',
            'nama' => $nama,
            'status_pegawai' => 'Pegawai Tetap',
            'tanggal_mulai_kerja' => '2024-01-01',
            'ptkp' => 'TK/0',
            'gaji_pokok' => 2500000,
            'tunjangan_bpjs_kes' => $nama === 'ANI',
        ]);

        PayrollDetail::create([
            'payroll_id' => $payroll->id,
            'employee_id' => $employee->id,
            'hari_kerja' => 22,
            'hari_masuk' => 22,
            'jam_terlambat' => 0,
            'gaji_pokok' => 2500000,
            'tunjangan_jabatan' => 0,
            'tunjangan_lain' => $nama === 'ANI' ? json_encode(['1' => ['perusahaan' => 100000, 'karyawan' => 25000]]) : '[]',
            'potongan_tidak_masuk' => 0,
            'potongan_terlambat' => 0,
            'potongan_lain' => 0,
        ]);

        return $employee;
    });
});

test('slip semua karyawan bisa diunduh sebagai satu PDF', function () {
    $response = $this->actingAs($this->admin)
        ->get('/payroll/2026-12/slip-semua/pdf?status=Pegawai%20Tetap')
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf');

    $pdf = $response->getContent();
    expect($pdf)->toStartWith('%PDF')
        // Satu halaman per karyawan
        ->and(preg_match_all('#/Type\s*/Page[^s]#', $pdf))->toBe(3)
        ->and($response->headers->get('Content-Disposition'))->toContain('Slip_Gaji_Desember_2026_Pegawai_Tetap.pdf');
});

test('slip semua karyawan bisa diunduh sebagai satu Excel', function () {
    $response = $this->actingAs($this->admin)
        ->get('/payroll/2026-12/slip-semua/excel?status=Pegawai%20Tetap')
        ->assertOk();

    $path = tempnam(sys_get_temp_dir(), 'slip').'.xlsx';
    file_put_contents($path, $response->streamedContent());
    $sheet = IOFactory::load($path)->getActiveSheet();
    unlink($path);

    $values = collect($sheet->toArray(null, true, false))->flatten()->filter()->values();

    // Urut nama, masing-masing dengan gaji diterimanya
    $nama = $values->filter(fn ($v) => in_array($v, ['ANI', 'BUDI', 'CITRA'], true))->unique()->values()->all();
    expect($nama)->toBe(['ANI', 'BUDI', 'CITRA'])
        ->and($values->filter(fn ($v) => $v === 'GAJI DITERIMA')->count())->toBe(3)
        ->and($values->contains('BPJS Kesehatan'))->toBeTrue()
        // ANI: 2.500.000 + 100.000 - (100.000 + 25.000)
        ->and($values->contains(2475000))->toBeTrue()
        ->and(count($sheet->getBreaks()))->toBe(2);
});

test('karyawan (role users) tidak bisa mengunduh slip semua karyawan', function () {
    $karyawan = User::find($this->employees->first()->user_id);
    $karyawan->assignRole('users');

    $this->actingAs($karyawan)->get('/payroll/2026-12/slip-semua/pdf?status=Pegawai%20Tetap')->assertForbidden();
    $this->actingAs($karyawan)->get('/payroll/2026-12/slip-semua/excel?status=Pegawai%20Tetap')->assertForbidden();
});

test('slip satuan masih bisa dicetak', function () {
    $ani = $this->employees->firstWhere('nama', 'ANI');

    $this->actingAs($this->admin)
        ->get("/payroll/2026-12/slip/{$ani->id}?status=Pegawai%20Tetap")
        ->assertOk()
        ->assertSee('ANI')
        ->assertSee('BPJS Kesehatan')
        ->assertSee('2.475.000')
        ->assertSee('window.print()', false);
});
