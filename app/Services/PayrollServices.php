<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\Payrolls;
use App\Models\PayrollDetail;
use App\Models\Tunjangan;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class PayrollServices
{
    /**
     * Pemetaan id tunjangan ke checkbox di data karyawan.
     */
    public const TUNJANGAN_CHECKBOX = [
        '1' => 'tunjangan_bpjs_kes',
        '2' => 'tunjangan_jht',
        '3' => 'tunjangan_jkk',
        '4' => 'tunjangan_jkm',
        '5' => 'tunjangan_pensiun',
    ];

    protected $payrollsModel;
    protected $payrollDetailModel;

    public function __construct()
    {
        $this->payrollsModel = new Payrolls();
        $this->payrollDetailModel = new PayrollDetail();
    }

    public function getAll(): Builder
    {
        return $this->payrollsModel->with(['details', 'details.employee', 'details.employee.kantorCabang', 'details.employee.jabatan'])->newQuery();
    }

    public function findId(int $id): Model
    {
        return $this->payrollsModel->with(['details', 'details.employee', 'details.employee.kantorCabang', 'details.employee.jabatan'])->findOrFail($id);
    }

    public function create(array $data): Payrolls
    {
        return $this->payrollsModel->create($data);
    }

    public function update(int $id, array $data): Payrolls
    {
        $payroll = $this->findId($id);
        $payroll->update($data);
        return $payroll->fresh();
    }

    public function delete(int $id): void
    {
        $payroll = $this->findId($id);
        $payroll->delete();
    }

    public function getByEmployeeAndMonth(int $employeeId, string $bulan): ?PayrollDetail
    {
        return $this->payrollDetailModel->whereHas('payroll', function ($query) use ($bulan) {
            $query->where('bulan', $bulan);
        })->where('employee_id', $employeeId)->first();
    }

    public function generatePayroll(string $bulan, ?string $status = null): int
    {
        // Create payroll header
        $payrollHeader = Payrolls::updateOrCreate(
            [
                'bulan' => $bulan,
                'status_pegawai' => $status,
            ],
            [
                'status' => 'draft',
                'created_by' => auth()->id(),
                'updated_by' => auth()->id(),
            ]
        );

        $employees = \App\Models\Employee::with(['kantorCabang', 'jabatan'])
            ->where('status_pegawai', $status)
            ->get();
        $count = 0;

        foreach ($employees as $employee) {
            $existing = PayrollDetail::where('payroll_id', $payrollHeader->id)
                ->where('employee_id', $employee->id)
                ->first();

            if (!$existing) {
                PayrollDetail::create([
                    'payroll_id' => $payrollHeader->id,
                    'employee_id' => $employee->id,
                    'gaji_pokok' => $employee->gaji_pokok,
                    'tunjangan_jabatan' => $employee->tunjangan_jabatan,
                    'hari_kerja' => 0,
                    'hari_masuk' => 0,
                    'jam_terlambat' => 0,
                    'tunjangan_lain' => '[]',
                    'potongan_tidak_masuk' => 0,
                    'potongan_terlambat' => 0,
                    'potongan_lain' => 0,
                    'created_by' => auth()->id(),
                    'updated_by' => auth()->id(),
                ]);
                $count++;
            }
        }

        return $count;
    }

    /**
     * Samakan tunjangan BPJS di payroll draft seorang karyawan dengan checkbox
     * tunjangannya saat ini. Payroll published tidak disentuh karena sudah
     * menjadi catatan historis.
     *
     * Tanpa ini, mematikan checkbox BPJS setelah draft tersimpan tidak mengubah
     * tunjangan_lain yang sudah tersimpan, sehingga slip dan total gaji tetap
     * memotong BPJS.
     */
    public function syncDraftTunjangan(Employee $employee): int
    {
        $details = PayrollDetail::where('employee_id', $employee->id)
            ->whereHas('payroll', fn ($query) => $query->where('status', 'draft'))
            ->get();

        if ($details->isEmpty()) {
            return 0;
        }

        $tunjanganList = Tunjangan::all();
        $taxService = new TaxService();
        $count = 0;

        foreach ($details as $detail) {
            $gajiPokok = (float) $detail->gaji_pokok;
            $decoded = json_decode((string) $detail->tunjangan_lain, true) ?? [];
            $stored = array_is_list($decoded)
                ? collect($decoded)->keyBy(fn ($t) => (string) ($t['id'] ?? 0))->all()
                : $decoded;

            // Sama dengan halaman input payroll: nilai tersimpan (termasuk hasil edit manual)
            // dipertahankan, tunjangan yang baru dicentang dihitung dari persentase x gaji pokok
            $tunjanganLain = [];
            foreach ($tunjanganList as $tunjangan) {
                $tunjanganId = (string) $tunjangan->id;
                $checkbox = self::TUNJANGAN_CHECKBOX[$tunjanganId] ?? null;
                if ($checkbox && !$employee->$checkbox) {
                    continue;
                }

                $tunjanganLain[$tunjanganId] = is_array($stored[$tunjanganId] ?? null)
                    ? [
                        'perusahaan' => (float) ($stored[$tunjanganId]['perusahaan'] ?? 0),
                        'karyawan' => (float) ($stored[$tunjanganId]['karyawan'] ?? 0),
                    ]
                    : [
                        'perusahaan' => (float) ($tunjangan->perusahaan > 0 ? round($tunjangan->perusahaan / 100 * $gajiPokok) : 0),
                        'karyawan' => (float) ($tunjangan->karyawan > 0 ? round($tunjangan->karyawan / 100 * $gajiPokok) : 0),
                    ];
            }

            if ($tunjanganLain == $decoded) {
                continue;
            }

            // PPh21 dihitung ulang dengan rumus yang sama seperti PayrollController::store()
            $totalTunjanganPerusahaanPajak = 0;
            foreach ($tunjanganLain as $tunjanganId => $t) {
                // JHT (id = 2) dan Pensiun (id = 5) tidak ikut dasar pajak
                if ($tunjanganId !== '2' && $tunjanganId !== '5') {
                    $totalTunjanganPerusahaanPajak += $t['perusahaan'];
                }
            }
            $totalPotonganAbsen = (float) $detail->potongan_tidak_masuk + (float) $detail->potongan_terlambat;
            $grossSalary = $gajiPokok
                + (float) $detail->tunjangan_jabatan
                + (float) $detail->insentif
                + (float) $detail->uang_hadir
                + (float) $detail->lembur
                + (float) $detail->reward
                + (float) $detail->lain_lain
                + max(0, $totalTunjanganPerusahaanPajak - $totalPotonganAbsen);
            $taxResult = $taxService->hitungPPh21($grossSalary, $employee->ptkp ?? 'TK/0');

            // update() memicu calculateTotals() sehingga total & gaji bersih ikut dihitung ulang
            $detail->update([
                'tunjangan_lain' => json_encode($tunjanganLain),
                'pph21_amount' => $taxResult['pph21_bulanan'],
                'tax_method' => $taxResult['method'],
                'tax_rate_applied' => $taxResult['tarif'],
                'updated_by' => auth()->id() ?? $detail->updated_by,
            ]);
            $count++;
        }

        return $count;
    }

    public function publishPayroll(string $bulan): int
    {
        return Payrolls::where('bulan', $bulan)->update([
            'status' => 'published',
            'tanggal_pembayaran' => now(),
            'updated_by' => auth()->id(),
        ]);
    }
}
