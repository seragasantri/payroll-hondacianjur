<?php

namespace App\Http\Controllers;

use App\Http\Requests\PayrollStoreRequest;
use App\Http\Requests\PayrollUpdateRequest;
use App\Http\Resources\PayrollResource;
use App\Models\Employee;
use App\Models\Payrolls;
use App\Models\PayrollDetail;
use App\Models\Tunjangan;
use App\Services\PayrollServices;
use App\Services\SlipGajiExport;
use App\Services\TaxService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class PayrollController extends Controller
{
    protected $payrollServices;

    public function __construct()
    {
        $this->payrollServices = new PayrollServices();
        $this->taxService = new TaxService();
    }

    /**
     * Display a listing of the resource (payrolls header).
     */
    public function index(Request $request)
    {
        $user = Auth::user();

        // Manual authorization check
        $roleNames = $user->getRoleNames()->toArray();
        $hasAccess = $user->hasPermissionTo('payroll.view any')
            || in_array('Super Admin', $roleNames)
            || in_array('users', $roleNames);

        if (!$hasAccess) {
            abort(403, 'Unauthorized');
        }

        $isUsersRole = in_array('users', $roleNames);

        // If user has 'users' role, only show their own payroll data
        if ($isUsersRole) {
            // Get employee data associated with this user (include soft-deleted for historical data)
            $employee = Employee::withTrashed()->where('user_id', $user->id)->first();

            if (!$employee) {
                return Inertia::render('payroll/index', [
                    'payrollSummary' => [
                        'data' => [],
                        'links' => [],
                        'meta' => []
                    ]
                ]);
            }

            // Get published payrolls that contain this employee's data
            $payrollSummary = Payrolls::select('id', 'bulan', 'status_pegawai', 'status')
                ->where('status', 'published')
                ->whereHas('details', function ($query) use ($employee) {
                    $query->where('employee_id', $employee->id);
                })
                ->withCount('details')
                ->orderBy('bulan', 'desc')
                ->orderBy('status_pegawai', 'asc')
                ->paginate(12);

            return Inertia::render('payroll/index', [
                'payrollSummary' => $payrollSummary,
                'isKaryawan' => true
            ]);
        }

        // Admin/Super Admin sees all payrolls
        $payrollSummary = Payrolls::select('id', 'bulan', 'status_pegawai', 'status')
            ->withCount('details')
            ->orderBy('bulan', 'desc')
            ->orderBy('status_pegawai', 'asc')
            ->paginate(12);

        return Inertia::render('payroll/index', [
            'payrollSummary' => $payrollSummary,
            'isKaryawan' => false
        ]);
    }

    /**
     * Show payroll for a specific the form for creating month.
     */
    public function create(Request $request)
    {
        Gate::authorize('create', Payrolls::class);

        $bulan = $request->get('bulan', date('Y-m'));
        $status = $request->get('status');

        // Status is required
        if (!$status) {
            return redirect()->route('payroll.index')
                ->with('error', 'Status Pegawai wajib dipilih!');
        }

        // Check if this is THR (format: "THR YYYY")
        $isThr = str_starts_with($status, 'THR');

        // Check if payrolls header exists
        $payrollHeader = Payrolls::where('bulan', $bulan)
            ->when(!$isThr, function ($query) use ($status) {
                $query->where('status_pegawai', $status);
            })
            ->first();

        $payrollDetails = collect([]);
        if ($payrollHeader) {
            $payrollDetails = PayrollDetail::where('payroll_id', $payrollHeader->id)
                ->with(['employee' => function ($query) {
                    $query->withTrashed();
                }, 'employee.kantorCabang', 'employee.jabatan'])
                ->get()
                ->keyBy('employee_id');
        }

        // Get active employees
        $employees = \App\Models\Employee::with(['kantorCabang', 'jabatan'])
            ->whereNull('deleted_at')
            ->when(!$isThr, function ($query) use ($status) {
                $query->where('status_pegawai', $status);
            })
            ->orderBy('nama', 'asc')
            ->get();

        // If there's existing payroll (and not THR), also include soft-deleted employees that have payroll data
        if ($payrollHeader && !$isThr) {
            $existingEmployeeIds = $payrollDetails->pluck('employee_id')->toArray();
            $softDeletedEmployees = \App\Models\Employee::with(['kantorCabang', 'jabatan'])
                ->withTrashed()
                ->whereIn('id', $existingEmployeeIds)
                ->whereNotNull('deleted_at')
                ->orderBy('nama', 'asc')
                ->get();

            // Merge active employees with soft-deleted employees that have existing payroll
            $employees = $employees->merge($softDeletedEmployees);
        }

        $tunjanganList = \App\Models\Tunjangan::orderByRaw("CASE
            WHEN jenis_tunjangan = 'BPJS Kesehatan' THEN 1
            WHEN jenis_tunjangan = 'JKK' THEN 2
            WHEN jenis_tunjangan = 'JKM' THEN 3
            WHEN jenis_tunjangan = 'JHT' THEN 4
            WHEN jenis_tunjangan = 'Pensiun' THEN 5
            ELSE 6 END")->get();

        $employeesWithPayroll = $employees->map(function ($employee) use ($payrollDetails, $bulan, $tunjanganList) {
            $existing = $payrollDetails->get($employee->id);

            // Parse existing tunjangan data
            $existingTunjangan = [];
            if ($existing && $existing->tunjangan_lain) {
                $decoded = json_decode($existing->tunjangan_lain, true) ?? [];
                // Old rows stored a list of objects with an `id` key; newer rows store a map keyed by id.
                $existingTunjangan = array_is_list($decoded)
                    ? collect($decoded)->keyBy(fn ($t) => (string) ($t['id'] ?? 0))->all()
                    : $decoded;
            }

            // Use existing payroll values if available, otherwise use employee defaults
            $gajiPokok = $existing ? (float) $existing->gaji_pokok : (float) $employee->gaji_pokok;
            $tunjanganJabatan = $existing ? (float) $existing->tunjangan_jabatan : (float) $employee->tunjangan_jabatan;

            // Check bpjs checkbox settings
            $bpjsChecked = $employee->bpjs_ketenagakerjaan ?? false;
            $tunjanganBpjsKes = $employee->tunjangan_bpjs_kes ?? false;
            $tunjanganJht = $employee->tunjangan_jht ?? false;
            $tunjanganJkk = $employee->tunjangan_jkk ?? false;
            $tunjanganJkm = $employee->tunjangan_jkm ?? false;
            $tunjanganPensiun = $employee->tunjangan_pensiun ?? false;

            return [
                'id' => $employee->id,
                'nip' => $employee->nip,
                'nama' => $employee->nama,
                'tanggal_mulai_kerja' => $employee->tanggal_mulai_kerja,
                'kantorCabang' => $employee->kantorCabang?->name,
                'jabatan' => $employee->jabatan?->name,
                'ptkp' => $employee->ptkp ?? 'TK/0',
                'gaji_pokok' => $gajiPokok,
                'tunjangan_jabatan' => $tunjanganJabatan,
                'potongan_tidak_masuk' => (float) $employee->potongan_tidak_masuk,
                'potongan_terlambat' => (float) $employee->potongan_terlambat,
                'bpjs_ketenagakerjaan' => $bpjsChecked,
                'tunjangan_bpjs_kes' => $tunjanganBpjsKes,
                'tunjangan_jht' => $tunjanganJht,
                'tunjangan_jkk' => $tunjanganJkk,
                'tunjangan_jkm' => $tunjanganJkm,
                'tunjangan_pensiun' => $tunjanganPensiun,
                'tunjangan' => $tunjanganList->map(function ($tunjangan) use ($existingTunjangan, $employee, $gajiPokok, $tunjanganBpjsKes, $tunjanganJht, $tunjanganJkk, $tunjanganJkm, $tunjanganPensiun) {
                    $tunjanganId = (string) $tunjangan->id;

                    // Filter based on individual tunjangan checkbox settings
                    if ($tunjanganId === '1' && !$tunjanganBpjsKes) return null;
                    if ($tunjanganId === '2' && !$tunjanganJht) return null;
                    if ($tunjanganId === '3' && !$tunjanganJkk) return null;
                    if ($tunjanganId === '4' && !$tunjanganJkm) return null;
                    if ($tunjanganId === '5' && !$tunjanganPensiun) return null;

                    // Nilai yang sudah disimpan (termasuk hasil edit manual) dipakai apa adanya;
                    // persentase x gaji pokok hanya untuk tunjangan yang belum pernah disimpan.
                    $stored = $existingTunjangan[$tunjanganId] ?? null;
                    if (is_array($stored)) {
                        $nilaiPerusahaan = (float) ($stored['perusahaan'] ?? 0);
                        $nilaiKaryawan = (float) ($stored['karyawan'] ?? 0);
                    } else {
                        $nilaiPerusahaan = $tunjangan->perusahaan > 0
                            ? round($tunjangan->perusahaan / 100 * $gajiPokok)
                            : 0;
                        $nilaiKaryawan = $tunjangan->karyawan > 0
                            ? round($tunjangan->karyawan / 100 * $gajiPokok)
                            : 0;
                    }

                    return [
                        'id' => $tunjangan->id,
                        'jenis' => $tunjangan->jenis_tunjangan,
                        'perusahaan' => (float) $nilaiPerusahaan,
                        'karyawan' => (float) $nilaiKaryawan
                    ];
                })->filter()->values()->all(),
                'payroll' => $existing ? [
                    'id' => $existing->id,
                    'hari_kerja' => (int) $existing->hari_kerja,
                    'hari_masuk' => (int) $existing->hari_masuk,
                    'jam_terlambat' => (int) $existing->jam_terlambat,
                    'insentif' => (float) $existing->insentif,
                    'uang_hadir' => (float) $existing->uang_hadir,
                    'lembur' => (float) $existing->lembur,
                    'reward' => (float) $existing->reward,
                    'lain_lain' => (float) $existing->lain_lain,
                    'kasbon' => (float) $existing->kasbon,
                    'tunjangan_lain' => $existing->tunjangan_lain,
                    'potongan_tidak_masuk' => (float) $existing->potongan_tidak_masuk,
                    'potongan_terlambat' => (float) $existing->potongan_terlambat,
                    'potongan_lain' => (float) $existing->potongan_lain,
                    'total_gaji' => (float) $existing->total_gaji,
                    'total_potongan' => (float) $existing->total_potongan,
                    'gaji_bersih' => (float) $existing->gaji_bersih,
                    'pph21_amount' => (float) $existing->pph21_amount,
                    'tax_method' => $existing->tax_method,
                    'tax_rate_applied' => (float) $existing->tax_rate_applied,
                ] : null
            ];
        });

        return Inertia::render('payroll/create', [
            'bulan' => $bulan,
            'status' => $status,
            'payrollId' => $payrollHeader?->id,
            'employees' => $employeesWithPayroll,
            'tunjanganList' => $tunjanganList
        ]);
    }

    /**
     * Store payroll for a specific month (batch).
     */
    public function store(Request $request)
    {
        Gate::authorize('create', Payrolls::class);

        $bulan = $request->get('bulan');
        $status = $request->get('status');
        $publish = $request->boolean('publish', false);

        if (!$bulan) {
            return response()->json(['error' => 'Bulan is required'], 400);
        }

        // Create or update payrolls header
        $payrollHeader = Payrolls::updateOrCreate(
            [
                'bulan' => $bulan,
                'status_pegawai' => $status,
            ],
            [
                'status' => $publish ? 'published' : 'draft',
                'created_by' => auth()->id(),
                'updated_by' => auth()->id(),
            ]
        );

        $payrollData = $request->input('payroll', []);

        foreach ($payrollData as $employeeId => $data) {
            $employee = \App\Models\Employee::find($employeeId);
            if (!$employee) continue;

            $hariMasuk = (int) ($data['hari_masuk'] ?? 0);
            $hariKerja = (int) ($data['hari_kerja'] ?? 22);
            $hariTidakMasuk = max(0, $hariKerja - $hariMasuk);
            $potonganTidakMasuk = (float) ($hariTidakMasuk * ($employee->potongan_tidak_masuk ?? 0));

            $jamTerlambat = (int) ($data['jam_terlambat'] ?? 0);
            $potonganTerlambat = (float) ($jamTerlambat * ($employee->potongan_terlambat ?? 0));

            // Ensure numeric values
            $insentif = is_numeric($data['insentif'] ?? null) ? (float) $data['insentif'] : 0;
            $potonganLain = is_numeric($data['potongan_lain'] ?? null) ? (float) $data['potongan_lain'] : 0;

            // Get editable values (use from request, fallback to employee default)
            $gajiPokok = isset($data['gaji_pokok']) && is_numeric($data['gaji_pokok'])
                ? (float) $data['gaji_pokok']
                : (float) $employee->gaji_pokok;
            $tunjanganJabatan = isset($data['tunjangan_jabatan']) && is_numeric($data['tunjangan_jabatan'])
                ? (float) $data['tunjangan_jabatan']
                : (float) $employee->tunjangan_jabatan;

            // Get new fields values
            $uangHadir = isset($data['uang_hadir']) && is_numeric($data['uang_hadir'])
                ? (float) $data['uang_hadir']
                : 0;
            $lembur = isset($data['lembur']) && is_numeric($data['lembur'])
                ? (float) $data['lembur']
                : 0;
            $reward = isset($data['reward']) && is_numeric($data['reward'])
                ? (float) $data['reward']
                : 0;
            $lainLain = isset($data['lain_lain']) && is_numeric($data['lain_lain'])
                ? (float) $data['lain_lain']
                : 0;
            $kasbon = isset($data['kasbon']) && is_numeric($data['kasbon'])
                ? (float) $data['kasbon']
                : 0;

            // Calculate total tunjangan perusahaan and karyawan
            $tunjanganLainInput = $data['tunjangan'] ?? [];
            $totalTunjanganPerusahaan = 0;
            $totalPotonganKaryawan = 0;

            // Convert array to object with string keys for proper storage
            $tunjanganLain = [];
            $totalTunjanganPerusahaan = 0;
            $totalTunjanganPerusahaanPajak = 0; // For tax calculation (exclude JHT & Pensiun)
            foreach ($tunjanganLainInput as $t) {
                $tunjanganId = (string) ($t['id'] ?? 0);

                // Jangan percaya daftar dari browser: halaman input yang dibuka sebelum checkbox
                // karyawan dimatikan masih mengirim BPJS lama. Ikuti checkbox karyawan saat ini.
                $checkbox = PayrollServices::TUNJANGAN_CHECKBOX[$tunjanganId] ?? null;
                if ($checkbox && !$employee->$checkbox) {
                    continue;
                }

                $tunjanganLain[$tunjanganId] = [
                    'perusahaan' => (float) ($t['perusahaan'] ?? 0),
                    'karyawan' => (float) ($t['karyawan'] ?? 0),
                ];
                $perusahaanValue = (float) ($t['perusahaan'] ?? 0);
                $totalTunjanganPerusahaan += $perusahaanValue;

                // Exclude JHT (id = 2) and Pensiun (id = 5) from tax calculation (server uses 1-5)
                if ($tunjanganId !== '2' && $tunjanganId !== '5') {
                    $totalTunjanganPerusahaanPajak += $perusahaanValue;
                }
                $totalPotonganKaryawan += (float) ($t['karyawan'] ?? 0);
            }

            // Calculate gross salary for tax (PKP = total pendapatan - potongan absen, exclude JHT & Pensiun)
            // TJ Perusahaan dikurangi absen (tidak masuk + terlambat)
            $totalPotonganAbsen = $potonganTidakMasuk + $potonganTerlambat;
            $totalTunjanganPerusahaanPajakAbsen = max(0, $totalTunjanganPerusahaanPajak - $totalPotonganAbsen);
            $grossSalary = $gajiPokok + $tunjanganJabatan + $insentif + $uangHadir + $lembur + $reward + $lainLain + $totalTunjanganPerusahaanPajakAbsen;

            // Calculate PPh21 tax based on employee's PTKP
            $ptkpCode = $employee->ptkp ?? 'TK/0';
            $taxResult = $this->taxService->hitungPPh21($grossSalary, $ptkpCode);

            $pph21Amount = $taxResult['pph21_bulanan'];
            $taxMethod = $taxResult['method'];
            $taxRateApplied = $taxResult['tarif'];

            // Check if payroll detail exists
            $existing = PayrollDetail::where('payroll_id', $payrollHeader->id)
                ->where('employee_id', $employeeId)
                ->first();

            if ($existing) {
                $existing->update([
                    'hari_kerja' => $hariKerja,
                    'hari_masuk' => $hariMasuk,
                    'jam_terlambat' => $jamTerlambat,
                    'gaji_pokok' => $gajiPokok,
                    'tunjangan_jabatan' => $tunjanganJabatan,
                    'insentif' => $insentif,
                    'uang_hadir' => $uangHadir,
                    'lembur' => $lembur,
                    'reward' => $reward,
                    'lain_lain' => $lainLain,
                    'kasbon' => $kasbon,
                    'tunjangan_lain' => json_encode($tunjanganLain),
                    'potongan_tidak_masuk' => $potonganTidakMasuk,
                    'potongan_terlambat' => $potonganTerlambat,
                    'potongan_lain' => $potonganLain,
                    'pph21_amount' => $pph21Amount,
                    'tax_method' => $taxMethod,
                    'tax_rate_applied' => $taxRateApplied,
                    'updated_by' => auth()->id(),
                ]);
            } else {
                PayrollDetail::create([
                    'payroll_id' => $payrollHeader->id,
                    'employee_id' => $employeeId,
                    'hari_kerja' => $hariKerja,
                    'hari_masuk' => $hariMasuk,
                    'jam_terlambat' => $jamTerlambat,
                    'gaji_pokok' => $gajiPokok,
                    'tunjangan_jabatan' => $tunjanganJabatan,
                    'insentif' => $insentif,
                    'uang_hadir' => $uangHadir,
                    'lembur' => $lembur,
                    'reward' => $reward,
                    'lain_lain' => $lainLain,
                    'kasbon' => $kasbon,
                    'tunjangan_lain' => json_encode($tunjanganLain),
                    'potongan_tidak_masuk' => $potonganTidakMasuk,
                    'potongan_terlambat' => $potonganTerlambat,
                    'potongan_lain' => $potonganLain,
                    'pph21_amount' => $pph21Amount,
                    'tax_method' => $taxMethod,
                    'tax_rate_applied' => $taxRateApplied,
                    'created_by' => auth()->id(),
                    'updated_by' => auth()->id(),
                ]);
            }
        }

        $message = $publish
            ? 'Payroll bulan ' . $bulan . ' berhasil dipublish!'
            : 'Payroll bulan ' . $bulan . ' berhasil disimpan!';

        return redirect()->route('payroll.index')
            ->with('success', $message);
    }

    /**
     * Show payroll detail for a specific month (view only).
     */
    public function show($bulan, Request $request)
    {
        $user = Auth::user();
        $isUsersRole = $user->hasRole('users');

        // For users role, check if they have permission
        if ($isUsersRole) {
            $roleNames = $user->getRoleNames()->toArray();
            if (!in_array('users', $roleNames) && !in_array('Super Admin', $roleNames)) {
                abort(403, 'Unauthorized');
            }
        } else {
            Gate::authorize('viewAny', Payrolls::class);
        }

        $status = $request->get('status');

        // Get payrolls header
        $payrollHeader = Payrolls::where('bulan', $bulan)
            ->when($status && !str_starts_with($status, 'THR'), function ($query) use ($status) {
                $query->where('status_pegawai', $status);
            })
            ->first();

        if (!$payrollHeader) {
            return redirect()->route('payroll.index')
                ->with('error', 'Payroll tidak ditemukan!');
        }

        // For users role, only show their own data
        if ($isUsersRole) {
            $employee = Employee::withTrashed()->where('user_id', $user->id)->first();
            if (!$employee) {
                return redirect()->route('payroll.index')
                    ->with('error', 'Data karyawan tidak ditemukan!');
            }

            // Get only this employee's payroll detail (include soft-deleted employee)
            $payrollDetail = PayrollDetail::where('payroll_id', $payrollHeader->id)
                ->where('employee_id', $employee->id)
                ->with(['employee' => function ($query) {
                    $query->withTrashed();
                }, 'employee.kantorCabang', 'employee.jabatan'])
                ->first();

            $tunjanganList = \App\Models\Tunjangan::orderByRaw("CASE
            WHEN jenis_tunjangan = 'BPJS Kesehatan' THEN 1
            WHEN jenis_tunjangan = 'JKK' THEN 2
            WHEN jenis_tunjangan = 'JKM' THEN 3
            WHEN jenis_tunjangan = 'JHT' THEN 4
            WHEN jenis_tunjangan = 'Pensiun' THEN 5
            ELSE 6 END")->get();

            $existingTunjangan = [];
            if ($payrollDetail && $payrollDetail->tunjangan_lain) {
                $existingTunjangan = json_decode($payrollDetail->tunjangan_lain, true) ?? [];
            }

            // Use existing payroll values if available, otherwise use employee defaults
            $gajiPokok = $payrollDetail ? (float) $payrollDetail->gaji_pokok : (float) $employee->gaji_pokok;
            $tunjanganJabatan = $payrollDetail ? (float) $payrollDetail->tunjangan_jabatan : (float) $employee->tunjangan_jabatan;

            $employeeData = $employee->toArray();
            $employeeData['kantorCabang'] = $employee->kantorCabang?->name;
            $employeeData['jabatan'] = $employee->jabatan?->name;
            $employeeData['gaji_pokok'] = $gajiPokok;
            $employeeData['tunjangan_jabatan'] = $tunjanganJabatan;
            $employeeData['bpjs_ketenagakerjaan'] = $employee->bpjs_ketenagakerjaan ?? false;
            $employeeData['tunjangan_bpjs_kes'] = $employee->tunjangan_bpjs_kes ?? false;
            $employeeData['tunjangan_jht'] = $employee->tunjangan_jht ?? false;
            $employeeData['tunjangan_jkk'] = $employee->tunjangan_jkk ?? false;
            $employeeData['tunjangan_jkm'] = $employee->tunjangan_jkm ?? false;
            $employeeData['tunjangan_pensiun'] = $employee->tunjangan_pensiun ?? false;
            $employeeData['payroll'] = $payrollDetail ? [
                'id' => $payrollDetail->id,
                'hari_kerja' => (int) $payrollDetail->hari_kerja,
                'hari_masuk' => (int) $payrollDetail->hari_masuk,
                'jam_terlambat' => (int) $payrollDetail->jam_terlambat,
                'insentif' => (float) $payrollDetail->insentif,
                'uang_hadir' => (float) $payrollDetail->uang_hadir,
                'lembur' => (float) $payrollDetail->lembur,
                'reward' => (float) $payrollDetail->reward,
                'lain_lain' => (float) $payrollDetail->lain_lain,
                'kasbon' => (float) $payrollDetail->kasbon,
                'tunjangan_lain' => $payrollDetail->tunjangan_lain,
                'potongan_tidak_masuk' => (float) $payrollDetail->potongan_tidak_masuk,
                'potongan_terlambat' => (float) $payrollDetail->potongan_terlambat,
                'potongan_lain' => (float) $payrollDetail->potongan_lain,
                'total_gaji' => (float) $payrollDetail->total_gaji,
                'total_potongan' => (float) $payrollDetail->total_potongan,
                'gaji_bersih' => (float) $payrollDetail->gaji_bersih,
                'status' => $payrollHeader->status,
                'pph21_amount' => (float) $payrollDetail->pph21_amount,
                'tax_method' => $payrollDetail->tax_method,
                'tax_rate_applied' => (float) $payrollDetail->tax_rate_applied,
            ] : null;
            $employeeData['tunjangan'] = $tunjanganList->map(function ($tunjangan) use ($existingTunjangan, $employee, $gajiPokok) {
                $tunjanganId = (string) $tunjangan->id;

                // Get checkbox values
                $bpjsChecked = $employee->bpjs_ketenagakerjaan ?? false;
                $tunjanganBpjsKes = $employee->tunjangan_bpjs_kes ?? false;
                $tunjanganJht = $employee->tunjangan_jht ?? false;
                $tunjanganJkk = $employee->tunjangan_jkk ?? false;
                $tunjanganJkm = $employee->tunjangan_jkm ?? false;
                $tunjanganPensiun = $employee->tunjangan_pensiun ?? false;

                // If bpjs_ketenagakerjaan is not checked, don't show any bpjs-related tunjangan
                if (!$bpjsChecked) {
                    return null;
                }

                // Filter based on individual tunjangan checkbox settings
                if ($tunjanganId === '1' && !$tunjanganBpjsKes) return null;
                if ($tunjanganId === '2' && !$tunjanganJht) return null;
                if ($tunjanganId === '3' && !$tunjanganJkk) return null;
                if ($tunjanganId === '4' && !$tunjanganJkm) return null;
                if ($tunjanganId === '5' && !$tunjanganPensiun) return null;

                // Always calculate from percentage using payroll's gajiPokok (not from stored values)
                $nilaiPerusahaan = $tunjangan->perusahaan > 0
                    ? round($tunjangan->perusahaan / 100 * $gajiPokok)
                    : 0;
                $nilaiKaryawan = $tunjangan->karyawan > 0
                    ? round($tunjangan->karyawan / 100 * $gajiPokok)
                    : 0;
                return [
                    'id' => $tunjangan->id,
                    'jenis' => $tunjangan->jenis_tunjangan,
                    'perusahaan' => (float) $nilaiPerusahaan,
                    'karyawan' => (float) $nilaiKaryawan,
                ];
            })->filter()->values()->all();

            return Inertia::render('payroll/detail', [
                'bulan' => $payrollHeader->bulan,
                'status_pegawai' => $payrollHeader->status_pegawai,
                'status' => $payrollHeader->status,
                'employees' => [$employeeData],
            ]);
        }

        // Get payroll details - include soft-deleted employees for historical data
        $payrollDetails = PayrollDetail::where('payroll_id', $payrollHeader->id)
            ->with(['employee' => function ($query) {
                $query->withTrashed();
            }, 'employee.kantorCabang', 'employee.jabatan'])
            ->get()
            ->keyBy('employee_id');

        // Get employees from payroll details (includes soft-deleted)
        $employeeIds = $payrollDetails->pluck('employee_id')->toArray();
        $employees = \App\Models\Employee::with(['kantorCabang', 'jabatan'])
            ->withTrashed()
            ->whereIn('id', $employeeIds)
            ->orderBy('nama', 'asc')
            ->get();

        $tunjanganList = \App\Models\Tunjangan::orderByRaw("CASE
            WHEN jenis_tunjangan = 'BPJS Kesehatan' THEN 1
            WHEN jenis_tunjangan = 'JKK' THEN 2
            WHEN jenis_tunjangan = 'JKM' THEN 3
            WHEN jenis_tunjangan = 'JHT' THEN 4
            WHEN jenis_tunjangan = 'Pensiun' THEN 5
            ELSE 6 END")->get();

        $employeesWithPayroll = $employees->map(function ($employee) use ($payrollDetails, $bulan, $tunjanganList, $payrollHeader) {
            $existing = $payrollDetails->get($employee->id);

            $existingTunjangan = [];
            if ($existing && $existing->tunjangan_lain) {
                $decoded = json_decode($existing->tunjangan_lain, true) ?? [];
                // Old rows stored a list of objects with an `id` key; newer rows store a map keyed by id.
                $existingTunjangan = array_is_list($decoded)
                    ? collect($decoded)->keyBy(fn ($t) => (string) ($t['id'] ?? 0))->all()
                    : $decoded;
            }

            // Use existing payroll values if available, otherwise use employee defaults
            $gajiPokok = $existing ? (float) $existing->gaji_pokok : (float) $employee->gaji_pokok;
            $tunjanganJabatan = $existing ? (float) $existing->tunjangan_jabatan : (float) $employee->tunjangan_jabatan;

            // Check bpjs checkbox settings
            $bpjsChecked = $employee->bpjs_ketenagakerjaan ?? false;
            $tunjanganBpjsKes = $employee->tunjangan_bpjs_kes ?? false;
            $tunjanganJht = $employee->tunjangan_jht ?? false;
            $tunjanganJkk = $employee->tunjangan_jkk ?? false;
            $tunjanganJkm = $employee->tunjangan_jkm ?? false;
            $tunjanganPensiun = $employee->tunjangan_pensiun ?? false;

            return [
                'id' => $employee->id,
                'nip' => $employee->nip,
                'nama' => $employee->nama,
                'tanggal_mulai_kerja' => $employee->tanggal_mulai_kerja,
                'kantorCabang' => $employee->kantorCabang?->name,
                'jabatan' => $employee->jabatan?->name,
                'gaji_pokok' => $gajiPokok,
                'tunjangan_jabatan' => $tunjanganJabatan,
                'potongan_tidak_masuk' => (float) $employee->potongan_tidak_masuk,
                'potongan_terlambat' => (float) $employee->potongan_terlambat,
                'bpjs_ketenagakerjaan' => $bpjsChecked,
                'tunjangan_bpjs_kes' => $tunjanganBpjsKes,
                'tunjangan_jht' => $tunjanganJht,
                'tunjangan_jkk' => $tunjanganJkk,
                'tunjangan_jkm' => $tunjanganJkm,
                'tunjangan_pensiun' => $tunjanganPensiun,
                'tunjangan' => $tunjanganList->map(function ($tunjangan) use ($existingTunjangan, $existing, $gajiPokok, $tunjanganBpjsKes, $tunjanganJht, $tunjanganJkk, $tunjanganJkm, $tunjanganPensiun) {
                    $tunjanganId = (string) $tunjangan->id;
                    $stored = $existingTunjangan[$tunjanganId] ?? null;

                    // A saved payroll is a historical record: the amounts stored at save time decide
                    // what applies, not the employee's current checkboxes. Toggling a checkbox later
                    // must not retroactively change a month that was already calculated.
                    if ($stored !== null) {
                        $nilaiPerusahaan = (float) ($stored['perusahaan'] ?? 0);
                        $nilaiKaryawan = (float) ($stored['karyawan'] ?? 0);
                    } else {
                        if ($existing) return null;

                        if ($tunjanganId === '1' && !$tunjanganBpjsKes) return null;
                        if ($tunjanganId === '2' && !$tunjanganJht) return null;
                        if ($tunjanganId === '3' && !$tunjanganJkk) return null;
                        if ($tunjanganId === '4' && !$tunjanganJkm) return null;
                        if ($tunjanganId === '5' && !$tunjanganPensiun) return null;

                        $nilaiPerusahaan = $tunjangan->perusahaan > 0
                            ? round($tunjangan->perusahaan / 100 * $gajiPokok)
                            : 0;
                        $nilaiKaryawan = $tunjangan->karyawan > 0
                            ? round($tunjangan->karyawan / 100 * $gajiPokok)
                            : 0;
                    }

                    return [
                        'id' => $tunjangan->id,
                        'jenis' => $tunjangan->jenis_tunjangan,
                        'perusahaan' => (float) $nilaiPerusahaan,
                        'karyawan' => (float) $nilaiKaryawan
                    ];
                })->filter()->values()->all(),
                'payroll' => $existing ? [
                    'id' => $existing->id,
                    'hari_kerja' => (int) $existing->hari_kerja,
                    'hari_masuk' => (int) $existing->hari_masuk,
                    'jam_terlambat' => (int) $existing->jam_terlambat,
                    'insentif' => (float) $existing->insentif,
                    'uang_hadir' => (float) $existing->uang_hadir,
                    'lembur' => (float) $existing->lembur,
                    'reward' => (float) $existing->reward,
                    'lain_lain' => (float) $existing->lain_lain,
                    'kasbon' => (float) $existing->kasbon,
                    'tunjangan_lain' => $existing->tunjangan_lain,
                    'potongan_tidak_masuk' => (float) $existing->potongan_tidak_masuk,
                    'potongan_terlambat' => (float) $existing->potongan_terlambat,
                    'potongan_lain' => (float) $existing->potongan_lain,
                    'total_gaji' => (float) $existing->total_gaji,
                    'total_potongan' => (float) $existing->total_potongan,
                    'gaji_bersih' => (float) $existing->gaji_bersih,
                    'status' => $payrollHeader->status,
                    'pph21_amount' => (float) $existing->pph21_amount,
                    'tax_method' => $existing->tax_method,
                    'tax_rate_applied' => (float) $existing->tax_rate_applied,
                ] : null
            ];
        });

        return Inertia::render('payroll/detail', [
            'bulan' => $bulan,
            'status_pegawai' => $payrollHeader->status_pegawai,
            'status' => $payrollHeader->status,
            'employees' => $employeesWithPayroll,
            'tunjanganList' => $tunjanganList
        ]);
    }

    /**
     * Render a printable pay slip for one employee (browser print).
     */
    public function slip($bulan, $employeeId, Request $request)
    {
        $user = Auth::user();
        $isUsersRole = $user->hasRole('users');

        // The users role may only print its own slip; everyone else needs the payroll permission.
        if ($isUsersRole) {
            $ownEmployee = Employee::withTrashed()->where('user_id', $user->id)->first();
            if (!$ownEmployee || (int) $ownEmployee->id !== (int) $employeeId) {
                abort(403, 'Unauthorized');
            }
        } else {
            Gate::authorize('viewAny', Payrolls::class);
        }

        $payrollHeader = $this->findSlipPayrollHeader($bulan, $request->get('status'));

        $detail = PayrollDetail::where('payroll_id', $payrollHeader->id)
            ->where('employee_id', $employeeId)
            ->with([
                'employee' => function ($query) {
                    $query->withTrashed();
                },
                'employee.kantorCabang',
                'employee.jabatan',
            ])
            ->first();

        if (!$detail || !$detail->employee) {
            abort(404, 'Data slip gaji tidak ditemukan!');
        }

        return view('payroll.slip', $this->slipData($detail, $payrollHeader) + [
            'autoPrint' => !$request->boolean('preview'),
            'rupiah' => fn ($value) => number_format((float) $value, 0, ',', '.'),
        ]);
    }

    /**
     * Download every pay slip of one payroll as a single PDF, one slip per page.
     */
    public function slipSemuaPdf($bulan, Request $request)
    {
        [$payrollHeader, $details] = $this->slipSemuaDetails($bulan, $request);

        // Drawing a hundred-plus pages takes longer than an ordinary request.
        set_time_limit(300);

        $pdf = $this->slipGajiExport()->pdf(
            $details->map(fn ($detail) => $this->slipData($detail, $payrollHeader))->all()
        );

        $filename = $this->slipSemuaFilename($payrollHeader) . '.pdf';

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }

    /**
     * Download every pay slip of one payroll as a single Excel sheet, one slip per printed page.
     */
    public function slipSemuaExcel($bulan, Request $request)
    {
        [$payrollHeader, $details] = $this->slipSemuaDetails($bulan, $request);

        set_time_limit(300);

        $spreadsheet = $this->slipGajiExport()->excel(
            $details->map(fn ($detail) => $this->slipData($detail, $payrollHeader))->all()
        );

        $filename = $this->slipSemuaFilename($payrollHeader) . '.xlsx';
        $writer = \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($spreadsheet, 'Xlsx');

        return response()->streamDownload(function () use ($writer) {
            $writer->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    private function slipGajiExport(): SlipGajiExport
    {
        return new SlipGajiExport('PUSAKA MITRA RAYA', public_path('assets/images/logo_2.png'));
    }

    /**
     * Payroll header and all its slip rows (sorted by name) for the bulk slip downloads.
     *
     * Only for payroll staff: the users role can print just its own slip through slip().
     */
    private function slipSemuaDetails($bulan, Request $request): array
    {
        if (Auth::user()->hasRole('users')) {
            abort(403, 'Unauthorized');
        }
        Gate::authorize('viewAny', Payrolls::class);

        $payrollHeader = $this->findSlipPayrollHeader($bulan, $request->get('status'));

        $details = PayrollDetail::where('payroll_id', $payrollHeader->id)
            ->with([
                'employee' => function ($query) {
                    $query->withTrashed();
                },
                'employee.kantorCabang',
                'employee.jabatan',
            ])
            ->get()
            ->filter(fn ($detail) => $detail->employee)
            ->sortBy(fn ($detail) => $detail->employee->nama, SORT_NATURAL | SORT_FLAG_CASE)
            ->values();

        if ($details->isEmpty()) {
            abort(404, 'Belum ada data slip gaji untuk payroll ini!');
        }

        return [$payrollHeader, $details];
    }

    private function findSlipPayrollHeader($bulan, ?string $status): Payrolls
    {
        $payrollHeader = Payrolls::where('bulan', $bulan)
            ->when($status && !str_starts_with($status, 'THR'), function ($query) use ($status) {
                $query->where('status_pegawai', $status);
            })
            ->first();

        if (!$payrollHeader) {
            abort(404, 'Payroll tidak ditemukan!');
        }

        return $payrollHeader;
    }

    private function slipSemuaFilename(Payrolls $payrollHeader): string
    {
        $name = 'Slip Gaji ' . $this->formatPeriode($payrollHeader->bulan)
            . ($payrollHeader->status_pegawai ? ' ' . $payrollHeader->status_pegawai : '');

        return preg_replace('/[^A-Za-z0-9]+/', '_', trim($name));
    }

    /**
     * Everything a pay slip shows, built from the saved payroll_details row.
     *
     * Every nominal comes from the saved payroll_details row - the same record the
     * payroll list and the Excel exports read - so the slip can never drift from the
     * stored data. The totals are recomputed here from exactly the lines that get
     * printed, using the same formula as PayrollDetail::calculateTotals(), so a slip
     * always balances instead of showing items that do not add up to its total.
     */
    private function slipData(PayrollDetail $detail, Payrolls $payrollHeader): array
    {
        $tunjangan = $this->slipTunjanganRows($detail);
        $totalTunjanganPerusahaan = array_sum(array_column($tunjangan, 'perusahaan'));
        $totalTunjanganKaryawan = array_sum(array_column($tunjangan, 'karyawan'));

        $hariTidakMasuk = max(0, (int) $detail->hari_kerja - (int) $detail->hari_masuk);

        $pendapatan = [
            ['label' => 'GAJI POKOK', 'value' => (float) $detail->gaji_pokok],
            ['label' => 'TUNJANGAN JABATAN', 'value' => (float) $detail->tunjangan_jabatan],
            ['label' => 'INSENTIF BULANAN', 'value' => (float) $detail->insentif],
            ['label' => 'UANG HADIR', 'value' => (float) $detail->uang_hadir],
            ['label' => 'LEMBUR', 'value' => (float) $detail->lembur],
            ['label' => 'REWARD', 'value' => (float) $detail->reward],
            ['label' => 'LAIN-LAIN', 'value' => (float) $detail->lain_lain],
        ];

        $potongan = [
            ['label' => 'TIDAK MASUK (' . $hariTidakMasuk . ' hari)', 'value' => (float) $detail->potongan_tidak_masuk],
            ['label' => 'TERLAMBAT (' . (int) $detail->jam_terlambat . ' jam)', 'value' => (float) $detail->potongan_terlambat],
            ['label' => 'PINJAMAN KARYAWAN', 'value' => (float) $detail->kasbon],
            ['label' => 'PAJAK', 'value' => (float) $detail->pph21_amount],
            ['label' => 'LAIN - LAIN', 'value' => (float) $detail->potongan_lain],
        ];

        $totalPendapatan = array_sum(array_column($pendapatan, 'value')) + $totalTunjanganPerusahaan;
        $totalPotongan = array_sum(array_column($potongan, 'value'))
            + $totalTunjanganPerusahaan
            + $totalTunjanganKaryawan;

        return [
            'employee' => $detail->employee,
            'periode' => $this->formatPeriode($payrollHeader->bulan),
            'statusPegawai' => $payrollHeader->status_pegawai,
            'tanggalMasuk' => $detail->employee->tanggal_mulai_kerja
                ? \Carbon\Carbon::parse($detail->employee->tanggal_mulai_kerja)->format('d-m-Y')
                : '-',
            'pendapatan' => $pendapatan,
            'potongan' => $potongan,
            'tunjangan' => $tunjangan,
            'totalPendapatan' => $totalPendapatan,
            'totalPotongan' => $totalPotongan,
            'gajiBersih' => $totalPendapatan - $totalPotongan,
        ];
    }

    /**
     * Tunjangan lines for a pay slip, read from the amounts stored with the payroll.
     *
     * A saved payroll is a historical record: what was stored at save time decides what
     * the slip shows. The employee's current checkboxes are deliberately ignored here -
     * toggling one later must not change a month that was already calculated, otherwise
     * the printed lines stop matching the stored totals.
     */
    private function slipTunjanganRows(PayrollDetail $detail): array
    {
        $decoded = json_decode((string) $detail->tunjangan_lain, true);
        if (!is_array($decoded)) {
            return [];
        }

        // Old rows stored a list of objects with an `id` key; newer rows store a map keyed by id.
        $stored = array_is_list($decoded)
            ? collect($decoded)->keyBy(fn ($t) => (string) ($t['id'] ?? 0))->all()
            : $decoded;

        $tunjanganList = Tunjangan::orderByRaw("CASE
            WHEN jenis_tunjangan = 'BPJS Kesehatan' THEN 1
            WHEN jenis_tunjangan = 'JKK' THEN 2
            WHEN jenis_tunjangan = 'JKM' THEN 3
            WHEN jenis_tunjangan = 'JHT' THEN 4
            WHEN jenis_tunjangan = 'Pensiun' THEN 5
            ELSE 6 END")->get();

        $rows = [];
        foreach ($tunjanganList as $tunjangan) {
            $key = (string) $tunjangan->id;
            if (!isset($stored[$key]) || !is_array($stored[$key])) {
                continue;
            }

            $perusahaan = (float) ($stored[$key]['perusahaan'] ?? 0);
            $karyawan = (float) ($stored[$key]['karyawan'] ?? 0);

            // Nothing was applied for this tunjangan; printing an empty Rp 0 line only adds noise.
            if ($perusahaan == 0 && $karyawan == 0) {
                continue;
            }

            $rows[] = [
                'jenis' => $tunjangan->jenis_tunjangan,
                'perusahaan' => $perusahaan,
                'karyawan' => $karyawan,
            ];
        }

        return $rows;
    }

    /**
     * Turn a payroll period ("2026-03" or "THR 2026") into a human readable label.
     */
    private function formatPeriode(?string $bulan): string
    {
        if (!$bulan) {
            return '-';
        }

        if (str_starts_with($bulan, 'THR')) {
            return $bulan;
        }

        $parts = explode('-', $bulan);
        if (count($parts) !== 2) {
            return $bulan;
        }

        $monthNames = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
            'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
        $index = (int) $parts[1] - 1;

        return ($monthNames[$index] ?? $parts[1]) . ' ' . $parts[0];
    }

    /**
     * Export payroll to Excel.
     */
    public function export($bulan, Request $request)
    {
        $user = Auth::user();
        $isUsersRole = $user->hasRole('users');

        // Manual authorization check
        $roleNames = $user->getRoleNames()->toArray();
        $hasAccess = $user->hasPermissionTo('payroll.view any')
            || in_array('Super Admin', $roleNames)
            || in_array('users', $roleNames);

        if (!$hasAccess) {
            abort(403, 'Unauthorized');
        }

        $status = $request->get('status');

        // Get payrolls header
        $payrollHeader = Payrolls::where('bulan', $bulan)
            ->when($status, function ($query) use ($status) {
                $query->where('status_pegawai', $status);
            })
            ->first();

        // if (!$payrollHeader || $payrollHeader->status !== 'published') {
        //     return redirect()->route('payroll.index')
        //         ->with('error', 'Payroll belum dipublish!');
        // }

        // Get payroll details (include soft-deleted employees)
        $payrollDetailsQuery = PayrollDetail::where('payroll_id', $payrollHeader->id)
            ->whereHas('employee', function ($query) {
                $query->where('via_bca', true);
            })
            ->with(['employee' => function ($query) {
                $query->withTrashed();
            }, 'employee.kantorCabang', 'employee.jabatan']);

        // If user has 'users' role, only export their own data
        if ($isUsersRole) {
            $employee = Employee::withTrashed()->where('user_id', $user->id)->first();
            if (!$employee) {
                return redirect()->route('payroll.index')
                    ->with('error', 'Data karyawan tidak ditemukan!');
            }
            $payrollDetailsQuery->where('employee_id', $employee->id);
        }

        $payrollDetails = $payrollDetailsQuery->get();

        // Parse bulan to get date parts and Indonesian month name
        $bulanDate = \Carbon\Carbon::parse($bulan . '-01');
        $day = $bulanDate->format('d');
        $month = $bulanDate->format('m');
        $year = $bulanDate->format('y');

        $bulanIndo = [
            '01' => 'JANUARI',
            '02' => 'FEBRUARI',
            '03' => 'MARET',
            '04' => 'APRIL',
            '05' => 'MEI',
            '06' => 'JUNI',
            '07' => 'JULI',
            '08' => 'AGUSTUS',
            '09' => 'SEPTEMBER',
            '10' => 'OKTOBER',
            '11' => 'NOVEMBER',
            '12' => 'DESEMBER'
        ];
        $bulanName = $bulanIndo[$month] ?? strtoupper($bulan);
        $tahunFull = $bulanDate->format('Y');

        // Initialize counters for each status
        $counters = [
            'Pegawai Tetap' => 0,
            'Pegawai Kontrak' => 0
        ];

        // Create new Spreadsheet object
        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        // Set headers
        $headers = [
            'No',
            'Transaction ID',
            'Transfer Type',
            'Beneficiary ID',
            'Credited Account',
            'Receiver Name',
            'Amount',
            'NIP',
            'Remark',
            'Beneficiary email address',
            'Receiver Swift Code',
            'Receiver Cust Type',
            'Receiver Cust Residence'
        ];

        // Write headers
        $col = 'A';
        foreach ($headers as $header) {
            $sheet->setCellValue($col . '1', $header);
            $col++;
        }

        // Style headers
        $sheet->getStyle('A1:M1')->getFont()->setBold(true);
        $sheet->getStyle('A1:M1')->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);

        // Write data
        $row = 2;
        $no = 1;
        foreach ($payrollDetails as $detail) {
            $employee = $detail->employee;

            // Determine status code (1 = Tetap, 2 = Kontrak)
            $statusCode = ($employee->status_pegawai === 'Pegawai Kontrak') ? '2' : '1';

            // Increment counter for this status
            $counters[$employee->status_pegawai] = ($counters[$employee->status_pegawai] ?? 0) + 1;
            $urutan = str_pad($counters[$employee->status_pegawai], 3, '0', STR_PAD_LEFT);

            // Transaction ID: DDMMYY + Status Code + 3-digit sequential number
            $transactionId = $day . $month . $year . $statusCode . $urutan;

            $sheet->setCellValue('A' . $row, $no++);
            $sheet->setCellValue('B' . $row, $transactionId);
            $sheet->setCellValue('C' . $row, 'BCA');
            $sheet->setCellValue('D' . $row, '');
            $sheet->setCellValue('E' . $row, $employee->nomor_rekening ?? '');
            $sheet->setCellValue('F' . $row, $employee->nama ?? '');
            $sheet->setCellValue('G' . $row, $detail->gaji_bersih);
            $sheet->getStyle('G' . $row)->getNumberFormat()->setFormatCode('#,##0');
            $sheet->setCellValue('H' . $row, '');
            $sheet->setCellValue('I' . $row, 'GAJI ' . $bulanName . ' ' . $tahunFull);
            $sheet->setCellValue('J' . $row, $employee->email ?? '');
            $sheet->setCellValue('K' . $row, '14');
            $sheet->setCellValue('L' . $row, '1');
            $sheet->setCellValue('M' . $row, '1');

            $row++;
        }

        // Auto-size columns
        foreach (range('A', 'M') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        // Generate filename
        $filename = 'payroll_' . $bulan . '_' . str_replace(' ', '_', $status) . '.xlsx';

        // Output to browser
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment;filename="' . $filename . '"');
        header('Cache-Control: max-age=0');

        $writer = \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($spreadsheet, 'Xlsx');
        $writer->save('php://output');
        exit;
    }

    /**
     * Export payroll data to Tunai format (non-BCA employees)
     */
    public function exportTunai($bulan, Request $request)
    {
        $user = Auth::user();
        $isUsersRole = $user->hasRole('users');

        // Manual authorization check - only Super Admin can export Tunai
        $roleNames = $user->getRoleNames()->toArray();
        $hasAccess = $user->hasPermissionTo('payroll.view any')
            || in_array('Super Admin', $roleNames);

        if (!$hasAccess) {
            abort(403, 'Unauthorized');
        }

        $status = $request->get('status');

        // Get payrolls header
        $payrollHeader = Payrolls::where('bulan', $bulan)
            ->when($status && !str_starts_with($status, 'THR'), function ($query) use ($status) {
                $query->where('status_pegawai', $status);
            })
            ->first();

        // if (!$payrollHeader || $payrollHeader->status !== 'published') {
        //     return redirect()->route('payroll.index')
        //         ->with('error', 'Payroll belum dipublish!');
        // }

        // Get payroll details - filter by via_bca = false (Tunai)
        $payrollDetailsQuery = PayrollDetail::where('payroll_id', $payrollHeader->id)
            ->whereHas('employee', function ($query) {
                $query->where('via_bca', false);
            })
            ->with(['employee' => function ($query) {
                $query->withTrashed();
            }, 'employee.kantorCabang', 'employee.jabatan', 'employee.user']);

        $payrollDetails = $payrollDetailsQuery->get();

        // Use PhpSpreadsheet to create real Excel file
        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        // Set header styles
        $headerStyle = [
            'font' => ['bold' => true],
            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E0E0E0']],
            'alignment' => ['horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER],
            'borders' => [
                'allBorders' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN],
            ],
        ];

        // Headers
        $sheet->setCellValue('A1', 'No');
        $sheet->setCellValue('B1', 'Nama');
        $sheet->setCellValue('C1', 'NIP');
        $sheet->setCellValue('D1', 'Cabang');
        $sheet->setCellValue('E1', 'Jabatan');
        $sheet->setCellValue('F1', 'Keterangan');
        $sheet->setCellValue('G1', 'Gaji');

        $sheet->getStyle('A1:G1')->applyFromArray($headerStyle);

        // Format bulan for display
        $bulanDisplay = $bulan;
        if (str_starts_with($bulan, 'THR ')) {
            $tahun = str_replace('THR ', '', $bulan);
            $bulanDisplay = 'THR ' . $tahun;
        } else {
            $bulanName = [
                '01' => 'Januari',
                '02' => 'Februari',
                '03' => 'Maret',
                '04' => 'April',
                '05' => 'Mei',
                '06' => 'Juni',
                '07' => 'Juli',
                '08' => 'Agustus',
                '09' => 'September',
                '10' => 'Oktober',
                '11' => 'November',
                '12' => 'Desember'
            ];
            $bulanParts = explode('-', $bulan);
            if (count($bulanParts) == 2) {
                $bulanDisplay = ($bulanName[$bulanParts[1]] ?? $bulanParts[1]) . ' ' . $bulanParts[0];
            }
        }

        $row = 2;
        $no = 1;
        foreach ($payrollDetails as $detail) {
            $employee = $detail->employee;
            $nama = $employee->nama ?? '-';
            $nip = $employee->nip ?? '-';
            $cabang = $employee->kantorCabang->name ?? '-';
            $jabatan = $employee->jabatan->name ?? '-';
            // Gaji bersih = total pendapatan - semua potongan (termasuk pajak pph21)
            $gaji = $detail->gaji_bersih ?? 0;

            $sheet->setCellValue('A' . $row, $no);
            $sheet->setCellValue('B' . $row, $nama);
            $sheet->setCellValue('C' . $row, $nip);
            $sheet->setCellValue('D' . $row, $cabang);
            $sheet->setCellValue('E' . $row, $jabatan);
            $sheet->setCellValue('F' . $row, 'Gaji ' . $bulanDisplay);
            $sheet->setCellValue('G' . $row, $gaji);

            $row++;
            $no++;
        }

        // Auto-size columns
        foreach (['A', 'B', 'C', 'D', 'E', 'F', 'G'] as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        // Format currency column
        $sheet->getStyle('G2:G' . ($row - 1))
            ->getNumberFormat()
            ->setFormatCode('#,##0');

        // Set title
        $sheet->setTitle('Tunai');

        // Download file
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment;filename="Payroll_Tunai_' . $bulan . '.xlsx"');
        header('Cache-Control: max-age=0');

        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
        $writer->save('php://output');
        exit;
    }

    /**
     * Export detailed payroll data to Excel (.xlsx)
     */
    public function exportDetail($bulan, Request $request)
    {
        $user = Auth::user();
        $isUsersRole = $user->hasRole('users');

        // Manual authorization check
        $roleNames = $user->getRoleNames()->toArray();
        $hasAccess = $user->hasPermissionTo('payroll.view any')
            || in_array('Super Admin', $roleNames)
            || in_array('users', $roleNames);

        if (!$hasAccess) {
            abort(403, 'Unauthorized');
        }

        $status = $request->get('status');

        // Get payrolls header
        $payrollHeader = Payrolls::where('bulan', $bulan)
            ->when($status && !str_starts_with($status, 'THR'), function ($query) use ($status) {
                $query->where('status_pegawai', $status);
            })
            ->first();

        // if (!$payrollHeader || $payrollHeader->status !== 'published') {
        //     return redirect()->route('payroll.index')
        //         ->with('error', 'Payroll belum dipublish!');
        // }

        // Get payroll details (include soft-deleted employees)
        $payrollDetailsQuery = PayrollDetail::where('payroll_id', $payrollHeader->id)
            ->with(['employee' => function ($query) {
                $query->withTrashed();
            }, 'employee.kantorCabang', 'employee.jabatan', 'employee.user']);

        // If user has 'users' role, only export their own data
        if ($isUsersRole) {
            $employee = Employee::withTrashed()->where('user_id', $user->id)->first();
            if (!$employee) {
                return redirect()->route('payroll.index')
                    ->with('error', 'Data karyawan tidak ditemukan!');
            }
            $payrollDetailsQuery->where('employee_id', $employee->id);
        }

        $payrollDetails = $payrollDetailsQuery->get();

        // Get tunjangan list (ordered)
        $tunjanganList = Tunjangan::orderByRaw("CASE
            WHEN jenis_tunjangan = 'BPJS Kesehatan' THEN 1
            WHEN jenis_tunjangan = 'JKK' THEN 2
            WHEN jenis_tunjangan = 'JKM' THEN 3
            WHEN jenis_tunjangan = 'JHT' THEN 4
            WHEN jenis_tunjangan = 'Pensiun' THEN 5
            ELSE 6 END")->get()->keyBy('id');

        // Parse tunjangan_lain from each payroll detail
        foreach ($payrollDetails as $detail) {
            $tunjanganLain = $detail->tunjangan_lain;
            if (is_string($tunjanganLain)) {
                $detail->tunjangan_lain_parsed = json_decode($tunjanganLain, true) ?? [];
            } else {
                $detail->tunjangan_lain_parsed = [];
            }
        }

        // Use PhpSpreadsheet to create real Excel file
        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        // Set header styles
        $headerStyle = [
            'font' => ['bold' => true],
            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => '2777ff']],
            'font' => ['color' => ['rgb' => 'FFFFFF']],
            'alignment' => ['horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER],
        ];

        // Build dynamic headers based on tunjangan list
        $headers = [
            'No',
            'NIP',
            'Nama',
            'Cabang',
            'Jabatan',
            'Status',
            'Hari Kerja',
            'Hari Masuk',
            'Gaji Pokok',
            'Tunjangan Jabatan',
            'Insentif',
            'Uang Hadir',
            'Lembur',
            'Reward',
            'Lain-Lain',
        ];

        // Add tunjangan perusahaan columns
        foreach ($tunjanganList as $tunjangan) {
            $headers[] = $tunjangan->jenis_tunjangan . ' (Perusahaan)';
        }

        // Add total tunjangan column
        $headers[] = 'Total Tunjangan';

        // Add potongan columns
        foreach ($tunjanganList as $tunjangan) {
            $headers[] = $tunjangan->jenis_tunjangan . ' (Karyawan)';
        }

        // Add remaining columns
        $headers = array_merge($headers, [
            'Total Potongan',
            'Potongan Tidak Masuk',
            'Potongan Terlambat',
            'Kasbon',
            'Potongan Lain',
            'Pajak',
            'Gaji Bersih'
        ]);

        $column = 'A';
        foreach ($headers as $header) {
            $sheet->setCellValue($column . '1', $header);
            $column++;
        }

        // Convert column count to Excel column letter (handles more than 26 columns)
        $lastColNum = count($headers);
        $lastColLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($lastColNum);
        $headerRange = 'A1:' . $lastColLetter . '1';
        $sheet->getStyle($headerRange)->applyFromArray($headerStyle);

        // Number format for Indonesian locale
        $numberFormat = '#,##0';

        // Data
        $no = 1;
        $row = 2;
        $tunjanganCount = count($tunjanganList);
        foreach ($payrollDetails as $detail) {
            $employee = $detail->employee;

            // Get tunjangan values from payroll detail
            $tunjanganValues = [];
            if (!empty($detail->tunjangan_lain_parsed)) {
                $tunjanganValues = $detail->tunjangan_lain_parsed;
            }

            $totalTunjangan = 0;
            $totalPotonganKaryawan = 0;

            // Calculate per tunjangan
            $tunjanganPerusahaan = [];
            $tunjanganKaryawan = [];

            // Get checkbox settings from employee
            $bpjsChecked = $employee->bpjs_ketenagakerjaan ?? false;
            $tunjanganBpjsKes = $employee->tunjangan_bpjs_kes ?? false;
            $tunjanganJht = $employee->tunjangan_jht ?? false;
            $tunjanganJkk = $employee->tunjangan_jkk ?? false;
            $tunjanganJkm = $employee->tunjangan_jkm ?? false;
            $tunjanganPensiun = $employee->tunjangan_pensiun ?? false;

            foreach ($tunjanganList as $tunjangan) {
                $tunjanganId = (string) $tunjangan->id;

                // Check checkbox settings - if not checked, set value to 0
                $isChecked = true;
                if ($tunjanganId === '1' && !$tunjanganBpjsKes) $isChecked = false;
                if ($tunjanganId === '2' && !$tunjanganJht) $isChecked = false;
                if ($tunjanganId === '3' && !$tunjanganJkk) $isChecked = false;
                if ($tunjanganId === '4' && !$tunjanganJkm) $isChecked = false;
                if ($tunjanganId === '5' && !$tunjanganPensiun) $isChecked = false;

                // Get value from payroll or calculate from percentage
                $perusahaanValue = 0;
                $karyawanValue = 0;

                if ($isChecked) {
                    if (isset($tunjanganValues[$tunjanganId])) {
                        $perusahaanValue = isset($tunjanganValues[$tunjanganId]['perusahaan']) ? floatval($tunjanganValues[$tunjanganId]['perusahaan']) : 0;
                        $karyawanValue = isset($tunjanganValues[$tunjanganId]['karyawan']) ? floatval($tunjanganValues[$tunjanganId]['karyawan']) : 0;
                    } else {
                        // Calculate from percentage using payroll's gajiPokok
                        $gajiPokokExcel = (float) $detail->gaji_pokok;
                        $perusahaanValue = ($tunjangan->perusahaan / 100) * $gajiPokokExcel;
                        $karyawanValue = ($tunjangan->karyawan / 100) * $gajiPokokExcel;
                    }
                }

                $tunjanganPerusahaan[] = $perusahaanValue;
                $tunjanganKaryawan[] = $karyawanValue;
                $totalTunjangan += $perusahaanValue;
                $totalPotonganKaryawan += $karyawanValue;
            }

            $sheet->setCellValue('A' . $row, $no++);
            $sheet->setCellValue('B' . $row, $employee->nip);
            $sheet->setCellValue('C' . $row, $employee->nama);
            $sheet->setCellValue('D' . $row, $employee->kantorCabang?->name ?? '-');
            $sheet->setCellValue('E' . $row, $employee->jabatan?->name ?? '-');
            $sheet->setCellValue('F' . $row, $payrollHeader->status_pegawai);
            $sheet->setCellValue('G' . $row, $detail->hari_kerja);
            $sheet->setCellValue('H' . $row, $detail->hari_masuk);
            $sheet->setCellValue('I' . $row, $detail->gaji_pokok)->getStyle('I' . $row)->getNumberFormat()->setFormatCode($numberFormat);
            $sheet->setCellValue('J' . $row, $detail->tunjangan_jabatan)->getStyle('J' . $row)->getNumberFormat()->setFormatCode($numberFormat);
            $sheet->setCellValue('K' . $row, $detail->insentif)->getStyle('K' . $row)->getNumberFormat()->setFormatCode($numberFormat);
            $sheet->setCellValue('L' . $row, $detail->uang_hadir)->getStyle('L' . $row)->getNumberFormat()->setFormatCode($numberFormat);
            $sheet->setCellValue('M' . $row, $detail->lembur)->getStyle('M' . $row)->getNumberFormat()->setFormatCode($numberFormat);
            $sheet->setCellValue('N' . $row, $detail->reward)->getStyle('N' . $row)->getNumberFormat()->setFormatCode($numberFormat);
            $sheet->setCellValue('O' . $row, $detail->lain_lain)->getStyle('O' . $row)->getNumberFormat()->setFormatCode($numberFormat);

            // Add tunjangan perusahaan columns
            $col = 'P';
            foreach ($tunjanganPerusahaan as $value) {
                $sheet->setCellValue($col . $row, $value)->getStyle($col . $row)->getNumberFormat()->setFormatCode($numberFormat);
                $col++;
            }

            // Total Tunjangan
            $sheet->setCellValue($col . $row, $totalTunjangan)->getStyle($col . $row)->getNumberFormat()->setFormatCode($numberFormat);
            $col++;

            // Add potongan karyawan columns
            foreach ($tunjanganKaryawan as $value) {
                $sheet->setCellValue($col . $row, $value)->getStyle($col . $row)->getNumberFormat()->setFormatCode($numberFormat);
                $col++;
            }

            // Total Potongan
            $sheet->setCellValue($col . $row, $totalPotonganKaryawan)->getStyle($col . $row)->getNumberFormat()->setFormatCode($numberFormat);
            $col++;

            // Other deductions
            $sheet->setCellValue($col . $row, $detail->potongan_tidak_masuk)->getStyle($col . $row)->getNumberFormat()->setFormatCode($numberFormat);
            $col++;
            $sheet->setCellValue($col . $row, $detail->potongan_terlambat)->getStyle($col . $row)->getNumberFormat()->setFormatCode($numberFormat);
            $col++;
            $sheet->setCellValue($col . $row, $detail->kasbon)->getStyle($col . $row)->getNumberFormat()->setFormatCode($numberFormat);
            $col++;
            $sheet->setCellValue($col . $row, $detail->potongan_lain)->getStyle($col . $row)->getNumberFormat()->setFormatCode($numberFormat);
            $col++;
            $sheet->setCellValue($col . $row, $detail->pph21_amount)->getStyle($col . $row)->getNumberFormat()->setFormatCode($numberFormat);
            $col++;
            $sheet->setCellValue($col . $row, $detail->gaji_bersih)->getStyle($col . $row)->getNumberFormat()->setFormatCode($numberFormat);

            $row++;
        }

        // Auto-size columns
        $totalColumns = count($headers);
        for ($i = 1; $i <= $totalColumns; $i++) {
            $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i);
            $sheet->getColumnDimension($colLetter)->setAutoSize(true);
        }

        $filename = 'payroll_detail_' . $bulan . '_' . str_replace(' ', '_', $status) . '.xlsx';

        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment;filename="' . $filename . '"');
        header('Cache-Control: max-age=0');

        $writer = \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($spreadsheet, 'Xlsx');
        $writer->save('php://output');
        exit;
    }

    public function exportNonTunai($bulan, Request $request)
    {
        $user = Auth::user();
        $isUsersRole = $user->hasRole('users');

        // Manual authorization check
        $roleNames = $user->getRoleNames()->toArray();
        $hasAccess = $user->hasPermissionTo('payroll.view any')
            || in_array('Super Admin', $roleNames);

        if (!$hasAccess) {
            abort(403, 'Unauthorized');
        }

        $status = $request->get('status');

        // Get payrolls header
        $payrollHeader = Payrolls::where('bulan', $bulan)
            ->when($status && !str_starts_with($status, 'THR'), function ($query) use ($status) {
                $query->where('status_pegawai', $status);
            })
            ->first();

        // Get payroll details - filter by via_bca = true (Non Tunai / Transfer)
        $payrollDetailsQuery = PayrollDetail::where('payroll_id', $payrollHeader->id)
            ->whereHas('employee', function ($query) {
                $query->where('via_bca', true);
            })
            ->with(['employee' => function ($query) {
                $query->withTrashed();
            }, 'employee.kantorCabang', 'employee.jabatan', 'employee.user']);

        // If user has 'users' role, only export their own data
        if ($isUsersRole) {
            $employee = Employee::withTrashed()->where('user_id', $user->id)->first();
            if (!$employee) {
                return redirect()->route('payroll.index')
                    ->with('error', 'Data karyawan tidak ditemukan!');
            }
            $payrollDetailsQuery->where('employee_id', $employee->id);
        }

        $payrollDetails = $payrollDetailsQuery->get();

        // Use PhpSpreadsheet to create real Excel file
        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        // Set header styles
        $headerStyle = [
            'font' => ['bold' => true],
            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E0E0E0']],
            'alignment' => ['horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER],
            'borders' => [
                'allBorders' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN],
            ],
        ];

        // Headers
        $sheet->setCellValue('A1', 'No');
        $sheet->setCellValue('B1', 'Nama');
        $sheet->setCellValue('C1', 'NIP');
        $sheet->setCellValue('D1', 'Cabang');
        $sheet->setCellValue('E1', 'Jabatan');
        $sheet->setCellValue('F1', 'Keterangan');
        $sheet->setCellValue('G1', 'Gaji');

        $sheet->getStyle('A1:G1')->applyFromArray($headerStyle);

        // Format bulan for display
        $bulanDisplay = $bulan;
        if (str_starts_with($bulan, 'THR ')) {
            $tahun = str_replace('THR ', '', $bulan);
            $bulanDisplay = 'THR ' . $tahun;
        } else {
            $bulanName = [
                '01' => 'Januari',
                '02' => 'Februari',
                '03' => 'Maret',
                '04' => 'April',
                '05' => 'Mei',
                '06' => 'Juni',
                '07' => 'Juli',
                '08' => 'Agustus',
                '09' => 'September',
                '10' => 'Oktober',
                '11' => 'November',
                '12' => 'Desember'
            ];
            $bulanParts = explode('-', $bulan);
            if (count($bulanParts) == 2) {
                $bulanDisplay = ($bulanName[$bulanParts[1]] ?? $bulanParts[1]) . ' ' . $bulanParts[0];
            }
        }

        $row = 2;
        $no = 1;
        foreach ($payrollDetails as $detail) {
            $employee = $detail->employee;
            $nama = $employee->nama ?? '-';
            $nip = $employee->nip ?? '-';
            $cabang = $employee->kantorCabang->name ?? '-';
            $jabatan = $employee->jabatan->name ?? '-';
            // Gaji bersih = total pendapatan - semua potongan (termasuk pajak pph21)
            $gaji = $detail->gaji_bersih ?? 0;

            $sheet->setCellValue('A' . $row, $no);
            $sheet->setCellValue('B' . $row, $nama);
            $sheet->setCellValue('C' . $row, $nip);
            $sheet->setCellValue('D' . $row, $cabang);
            $sheet->setCellValue('E' . $row, $jabatan);
            $sheet->setCellValue('F' . $row, 'Gaji ' . $bulanDisplay);
            $sheet->setCellValue('G' . $row, $gaji);

            $row++;
            $no++;
        }

        // Auto-size columns
        foreach (['A', 'B', 'C', 'D', 'E', 'F', 'G'] as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        // Format currency column
        $sheet->getStyle('G2:G' . ($row - 1))
            ->getNumberFormat()
            ->setFormatCode('#,##0');

        // Set title
        $sheet->setTitle('Non Tunai');

        // Download file
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment;filename="Payroll_NonTunai_' . $bulan . '.xlsx"');
        header('Cache-Control: max-age=0');

        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
        $writer->save('php://output');
        exit;
    }


    /**
     * Show payroll for editing.
     */
    public function edit($bulan, Request $request)
    {
        Gate::authorize('update', Payrolls::class);

        // Get status from request or from existing payroll
        $status = $request->get('status');

        // Check if payroll is draft
        $payrollHeader = Payrolls::where('bulan', $bulan)
            ->when($status && !str_starts_with($status, 'THR'), function ($query) use ($status) {
                $query->where('status_pegawai', $status);
            })
            ->first();

        if ($payrollHeader && $payrollHeader->status !== 'draft') {
            return redirect()->route('payroll.index')
                ->with('error', 'Payroll yang sudah dipublish tidak dapat diedit!');
        }

        // If no status in request, get from existing payroll
        if (!$status && $payrollHeader) {
            $status = $payrollHeader->status_pegawai;
        }

        // Status is required
        if (!$status) {
            return redirect()->route('payroll.index')
                ->with('error', 'Status Pegawai wajib dipilih!');
        }

        return $this->create(new Request(['bulan' => $bulan, 'status' => $status]));
    }

    /**
     * Update payroll for a specific month.
     */
    public function update(Request $request, $bulan)
    {
        // Check if payroll is draft
        $status = $request->get('status');
        $payrollHeader = Payrolls::where('bulan', $bulan)
            ->when($status && !str_starts_with($status, 'THR'), function ($query) use ($status) {
                $query->where('status_pegawai', $status);
            })
            ->first();

        if ($payrollHeader && $payrollHeader->status !== 'draft') {
            return redirect()->route('payroll.index')
                ->with('error', 'Payroll yang sudah dipublish tidak dapat diedit!');
        }

        // Pass bulan from route parameter to the request
        $request->merge(['bulan' => $bulan]);
        return $this->store($request);
    }

    /**
     * Remove payroll for a specific month.
     */
    public function destroy($bulan)
    {
        Gate::authorize('delete', Payrolls::class);

        $status = request('status');

        // Check if payroll is draft
        $payrollHeader = Payrolls::where('bulan', $bulan)
            ->when($status && !str_starts_with($status, 'THR'), function ($query) use ($status) {
                $query->where('status_pegawai', $status);
            })
            ->first();

        if ($payrollHeader && $payrollHeader->status !== 'draft') {
            return redirect()->route('payroll.index')
                ->with('error', 'Payroll yang sudah dipublish tidak dapat dihapus!');
        }

        if ($payrollHeader) {
            $payrollHeader->delete();
        }

        return to_route('payroll.index');
    }

    /**
     * Check if payroll exists for a specific month.
     */
    public function check(Request $request)
    {
        $bulan = $request->get('bulan');
        $status = $request->get('status');

        if (!$bulan) {
            return response()->json(['exists' => false, 'message' => 'Bulan tidak valid']);
        }

        // Check if there's payroll for this month with the specific status
        $query = Payrolls::where('bulan', $bulan);

        // Handle THR status (e.g., "THR 2026")
        if ($status && str_starts_with($status, 'THR')) {
            $query->where('status_pegawai', $status);
        } elseif ($status) {
            $query->where('status_pegawai', $status);
        }

        $existing = $query->first();

        if ($existing) {
            return response()->json([
                'exists' => true,
                'message' => "Payroll bulan {$bulan} untuk status {$status} sudah ada!",
                'bulan' => $bulan,
                'status_pegawai' => $existing->status_pegawai,
                'payroll_status' => $existing->status
            ]);
        }

        return response()->json(['exists' => false]);
    }

    /**
     * Publish payroll for a month.
     */
    public function publish(Request $request)
    {
        Gate::authorize('publish', Payrolls::class);

        $bulan = $request->get('bulan', date('Y-m'));
        $status = $request->get('status');

        // Get payrolls for this bulan, filtered by status if provided
        $payrollQuery = Payrolls::where('bulan', $bulan);

        if ($status && !str_starts_with($status, 'THR')) {
            $payrollQuery->where('status_pegawai', $status);
        }

        $payrolls = $payrollQuery->get();

        if ($payrolls->isEmpty()) {
            return redirect()->route('payroll.index')
                ->with('error', 'Payroll tidak ditemukan!');
        }

        foreach ($payrolls as $payroll) {
            $payroll->update([
                'status' => 'published',
                'updated_by' => auth()->id(),
            ]);
        }

        $statusText = $status ? " untuk {$status}" : '';
        return redirect()->route('payroll.index')
            ->with('success', "Payroll bulan {$bulan}{$statusText} berhasil dipublish!");
    }
}
