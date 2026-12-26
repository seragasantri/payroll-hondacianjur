import { Head, router, usePage } from '@inertiajs/react';
import { ArrowLeft, Printer, Download, FileText, Calendar, User, Building, Briefcase, Lock } from 'lucide-react';
import { useState } from 'react';
import Swal from 'sweetalert2';
import AppLayout from '@/layouts/app-layout';
import type { BreadcrumbItem } from '@/types';

interface Tunjangan {
    id: number;
    jenis: string;
    perusahaan: number;
    karyawan: number;
}

interface PayrollData {
    id: number;
    hari_kerja: number;
    hari_masuk: number;
    jam_terlambat: number;
    insentif: number;
    uang_hadir: number;
    lembur: number;
    reward: number;
    lain_lain: number;
    kasbon: number;
    tunjangan_lain: string;
    potongan_tidak_masuk: number;
    potongan_terlambat: number;
    potongan_lain: number;
    total_gaji: number;
    total_potongan: number;
    gaji_bersih: number;
    status: string;
    pph21_amount?: number;
    tax_method?: string;
    tax_rate_applied?: number;
}

interface Employee {
    id: number;
    nip: string;
    nama: string;
    kantorCabang: string;
    jabatan: string;
    gaji_pokok: number;
    tunjangan_jabatan: number;
    potongan_tidak_masuk: number;
    potongan_terlambat: number;
    tanggal_mulai_kerja: string;
    tunjangan: Tunjangan[];
    payroll: PayrollData | null;
    bpjs_ketenagakerjaan?: boolean;
    tunjangan_bpjs_kes?: boolean;
    tunjangan_jht?: boolean;
    tunjangan_jkk?: boolean;
    tunjangan_jkm?: boolean;
    tunjangan_pensiun?: boolean;
}

interface Props {
    bulan: string;
    status_pegawai: string;
    status: string;
    employees: Employee[];
    tunjanganList: Tunjangan[];
}

const formatCurrency = (amount: number) => {
    return new Intl.NumberFormat('id-ID', {
        style: 'currency',
        currency: 'IDR',
        minimumFractionDigits: 0,
        maximumFractionDigits: 0,
    }).format(amount || 0);
};


const formatRupiah = (value: number) => {
    return new Intl.NumberFormat('id-ID', {
        style: 'currency',
        currency: 'IDR',
        minimumFractionDigits: 0,
        maximumFractionDigits: 0,
    }).format(value || 0);
};

const formatBulan = (bulan: string) => {
    if (!bulan) return '-';
    // Handle THR case (e.g., "THR 2026")
    if (bulan.startsWith('THR')) {
        return bulan;
    }
    const parts = bulan.split('-');
    if (parts.length !== 2) return bulan;
    const [year, month] = parts;
    const monthNames = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
    return `${monthNames[parseInt(month) - 1]} ${year}`;
};

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Dashboard',
        href: '/dashboard',
    },
    {
        title: 'Payroll',
        href: '/payroll'
    },
    {
        title: 'Detail',
        href: '#'
    }
];

export default function PayrollDetail({ bulan, status_pegawai, status, employees }: Props) {
    const { auth } = usePage().props;
    const isSuperAdmin = auth.user?.is_super_admin ?? false;
    // Bulk slip downloads are for payroll staff; employees (users role) only print their own slip.
    const canPrintAllSlips = !(auth.user?.roles ?? []).includes('users');
    const [expandedEmployee, setExpandedEmployee] = useState<number | null>(null);

    const isPublished = status === 'published';

    const toggleExpand = (employeeId: number) => {
        setExpandedEmployee(expandedEmployee === employeeId ? null : employeeId);
    };

    const handleExportNonTunai = () => {
        const params = new URLSearchParams({ bulan, status: status_pegawai });
        window.open(`/payroll/${bulan}/export-non-tunai?${params.toString()}`, '_blank');
    };

    const handleExportTunai = () => {
        const params = new URLSearchParams({ bulan, status: status_pegawai });
        window.open(`/payroll/${bulan}/export-tunai?${params.toString()}`, '_blank');
    };

    const handleExportDetail = () => {
        const params = new URLSearchParams({ bulan, status: status_pegawai });
        window.open(`/payroll/${bulan}/export-detail?${params.toString()}`, '_blank');
    };

    // The slip is rendered by the backend (resources/views/payroll/slip.blade.php) straight
    // from the saved payroll_details row, so the printed nominals always match the stored
    // data instead of being re-derived here from props.
    const handlePrintSlip = (employee: Employee) => {
        const params = new URLSearchParams({ status: status_pegawai });
        window.open(`/payroll/${encodeURIComponent(bulan)}/slip/${employee.id}?${params.toString()}`, '_blank');
    };

    const handleSlipSemua = (format: 'pdf' | 'excel') => {
        const params = new URLSearchParams({ status: status_pegawai });
        window.open(`/payroll/${encodeURIComponent(bulan)}/slip-semua/${format}?${params.toString()}`, '_blank');
    };

    const handleDownloadSlip = (employee: Employee) => {
        handlePrintSlip(employee);
    };

    const employeesWithPayroll = employees.filter(e => e.payroll);
    const totalGajiBersih = employeesWithPayroll.reduce((sum, e) => sum + (e.payroll?.gaji_bersih || 0), 0);
    const totalKaryawan = employeesWithPayroll.length;

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`Payroll ${formatBulan(bulan)}`} />
            <div className="flex h-full flex-1 flex-col gap-6 overflow-x-auto rounded-xl p-4 sm:p-6">

                <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4">
                    <div className="flex items-center gap-4">
                        <button
                            onClick={() => router.get('/payroll')}
                            className="inline-flex items-center justify-center gap-2 rounded-lg bg-gray-100 dark:bg-gray-800 hover:bg-gray-200 dark:hover:bg-gray-700 px-4 py-2 text-sm font-medium text-gray-700 dark:text-gray-300 transition-colors"
                        >
                            <ArrowLeft className="size-4" />
                            Kembali
                        </button>
                        <div>
                            <h1 className='text-3xl font-bold bg-gradient-to-r from-red-600 to-red-400 bg-clip-text text-transparent dark:from-red-400 dark:to-red-300'>
                                Payroll {formatBulan(bulan)}
                            </h1>
                            <div className="flex items-center gap-3 mt-1">
                                <span className="inline-flex items-center rounded-full bg-sky-100 dark:bg-sky-900/30 px-3 py-1 text-xs font-semibold text-sky-700 dark:text-sky-300">
                                    {status_pegawai}
                                </span>
                                {isPublished ? (
                                    <span className="inline-flex items-center rounded-full bg-sky-100 dark:bg-sky-900/30 px-3 py-1 text-xs font-semibold text-sky-700 dark:text-sky-300">
                                        Published
                                    </span>
                                ) : (
                                    <span className="inline-flex items-center rounded-full bg-sky-100 dark:bg-sky-900/30 px-3 py-1 text-xs font-semibold text-sky-700 dark:text-sky-300">
                                        Draft
                                    </span>
                                )}
                                <span className="text-muted-foreground text-sm">
                                    {totalKaryawan} Karyawan • Total {formatCurrency(totalGajiBersih)}
                                </span>
                            </div>
                        </div>
                    </div>

                    <div className="flex flex-wrap items-center gap-3">
                        <button
                            onClick={handleExportTunai}
                            className="inline-flex items-center justify-center gap-2 rounded-lg bg-gradient-to-r from-red-500 to-red-600 hover:from-red-600 hover:to-red-700 px-4 py-2 text-sm font-medium text-white shadow-md shadow-red-500/20 transition-all duration-200 hover:shadow-lg hover:shadow-red-500/30 hover:scale-105 active:scale-95"
                        >
                            <Download className="size-4" />
                            Tunai
                        </button>
                        <button
                            onClick={handleExportNonTunai}
                            className="inline-flex items-center justify-center gap-2 rounded-lg bg-gradient-to-r from-red-500 to-red-600 hover:from-red-600 hover:to-red-700 px-4 py-2 text-sm font-medium text-white shadow-md shadow-red-500/20 transition-all duration-200 hover:shadow-lg hover:shadow-red-500/30 hover:scale-105 active:scale-95"
                        >
                            <Download className="size-4" />
                            Non Tunai
                        </button>
                        <button
                            onClick={handleExportDetail}
                            className="inline-flex items-center justify-center gap-2 rounded-lg bg-gradient-to-r from-sky-500 to-sky-600 hover:from-sky-600 hover:to-sky-700 px-4 py-2 text-sm font-medium text-white shadow-md shadow-sky-500/20 transition-all duration-200 hover:shadow-lg hover:shadow-sky-500/30 hover:scale-105 active:scale-95"
                        >
                            <Download className="size-4" />
                            Detail
                        </button>
                        {canPrintAllSlips && employeesWithPayroll.length > 0 && (
                            <>
                                <button
                                    onClick={() => handleSlipSemua('pdf')}
                                    title="Unduh slip gaji semua karyawan dalam satu file PDF"
                                    className="inline-flex items-center justify-center gap-2 rounded-lg bg-gradient-to-r from-indigo-500 to-indigo-600 hover:from-indigo-600 hover:to-indigo-700 px-4 py-2 text-sm font-medium text-white shadow-md shadow-indigo-500/20 transition-all duration-200 hover:shadow-lg hover:shadow-indigo-500/30 hover:scale-105 active:scale-95"
                                >
                                    <Printer className="size-4" />
                                    Slip Semua (PDF)
                                </button>
                                <button
                                    onClick={() => handleSlipSemua('excel')}
                                    title="Unduh slip gaji semua karyawan dalam satu file Excel"
                                    className="inline-flex items-center justify-center gap-2 rounded-lg bg-gradient-to-r from-emerald-500 to-emerald-600 hover:from-emerald-600 hover:to-emerald-700 px-4 py-2 text-sm font-medium text-white shadow-md shadow-emerald-500/20 transition-all duration-200 hover:shadow-lg hover:shadow-emerald-500/30 hover:scale-105 active:scale-95"
                                >
                                    <FileText className="size-4" />
                                    Slip Semua (Excel)
                                </button>
                            </>
                        )}
                    </div>

                </div>

                <div className="border rounded-2xl overflow-hidden bg-white dark:bg-gray-900 shadow-lg shadow-sky-100 dark:shadow-none">
                    <div className="overflow-x-auto">
                        <table className='w-full min-w-[1000px]'>
                            <thead className='bg-gradient-to-r from-red-500 to-red-600 dark:from-red-700 dark:to-red-800'>
                                <tr>
                                    <th className='px-4 py-4 text-left text-sm font-bold text-white w-12'>#</th>
                                    <th className='px-4 py-4 text-left text-sm font-bold text-white'>Karyawan</th>
                                    <th className='px-4 py-4 text-left text-sm font-bold text-white'>Kantor Cabbang</th>
                                    <th className='px-4 py-4 text-left text-sm font-bold text-white'>Jabatan</th>
                                    <th className='px-4 py-4 text-right text-sm font-bold text-white'>Gaji Pokok</th>
                                    <th className='px-4 py-4 text-right text-sm font-bold text-white'>Total Gaji</th>
                                    <th className='px-4 py-4 text-right text-sm font-bold text-white'>Total Potongan</th>
                                    <th className='px-4 py-4 text-right text-sm font-bold text-white'>Gaji Bersih</th>
                                    <th className='px-4 py-4 text-left text-sm font-bold text-white'>Status</th>
                                    <th className='rounded-tr-2xl px-4 py-4 text-center text-sm font-bold text-white w-32'>Aksi</th>
                                </tr>
                            </thead>

                            <tbody className='divide-y divide-gray-200 dark:divide-gray-800'>
                                {!isPublished && employeesWithPayroll.length === 0 ? (
                                    <tr>
                                        <td colSpan={10} className="px-4 py-12 text-center">
                                            <div className="flex flex-col items-center gap-3">
                                                <div className="size-16 rounded-full bg-sky-100 dark:bg-sky-900/20 flex items-center justify-center">
                                                    <FileText className="size-8 text-red-500 dark:text-sky-400" />
                                                </div>
                                                <p className="text-muted-foreground font-medium">Belum ada payroll untuk bulan ini</p>
                                            </div>
                                        </td>
                                    </tr>
                                ) : (
                                    employeesWithPayroll.map((employee, index) => (
                                        <>
                                            <tr key={employee.id} className="hover:bg-sky-50/50 dark:hover:bg-gray-800/50 transition-colors">
                                                <td className="px-4 py-4 text-center">
                                                    <span className="inline-flex items-center justify-center size-8 rounded-full bg-gradient-to-br from-sky-100 to-sky-200 dark:from-sky-900/30 dark:to-sky-800/30 text-sky-600 dark:text-sky-400 font-bold text-sm">
                                                        {index + 1}
                                                    </span>
                                                </td>
                                                <td className="px-4 py-4">
                                                    <div className="flex items-center gap-3">
                                                        <div className="size-10 rounded-full bg-sky-100 dark:bg-sky-900/30 flex items-center justify-center">
                                                            <User className="size-5 text-sky-600 dark:text-sky-400" />
                                                        </div>
                                                        <div>
                                                            <p className="font-semibold text-gray-900 dark:text-white">{employee.nama}</p>
                                                            <p className="text-xs text-gray-500 dark:text-gray-400">{employee.nip}</p>
                                                        </div>
                                                    </div>
                                                </td>
                                                <td className="px-4 py-4">
                                                    <span className="inline-flex items-center rounded-full bg-sky-100 dark:bg-sky-900/30 px-3 py-1 text-xs font-semibold text-sky-700 dark:text-sky-300">
                                                        {employee.kantorCabang || '-'}
                                                    </span>
                                                </td>
                                                <td className="px-4 py-4 text-gray-900 dark:text-gray-300">
                                                    {employee.jabatan || '-'}
                                                </td>
                                                <td className="px-4 py-4 text-right text-gray-900 dark:text-gray-300">
                                                    {formatCurrency(employee.gaji_pokok)}
                                                </td>
                                                <td className="px-4 py-4 text-right text-sky-600 dark:text-sky-400 font-medium">
                                                    {formatCurrency(employee.payroll?.total_gaji || 0)}
                                                </td>
                                                <td className="px-4 py-4 text-right text-red-600 dark:text-red-400">
                                                    {formatCurrency(employee.payroll?.total_potongan || 0)}
                                                </td>
                                                <td className="px-4 py-4 text-right">
                                                    <span className="font-bold text-sky-600 dark:text-sky-400">
                                                        {formatCurrency(employee.payroll?.gaji_bersih || 0)}
                                                    </span>
                                                </td>
                                                <td className="px-4 py-4">
                                                    {employee.payroll?.status === 'published' ? (
                                                        <span className="inline-flex items-center rounded-full bg-sky-100 dark:bg-sky-900/30 px-2 py-0.5 text-xs font-semibold text-sky-700 dark:text-sky-300">Published</span>
                                                    ) : employee.payroll?.status === 'paid' ? (
                                                        <span className="inline-flex items-center rounded-full bg-sky-100 dark:bg-sky-900/30 px-2 py-0.5 text-xs font-semibold text-sky-700 dark:text-sky-300">Lunas</span>
                                                    ) : (
                                                        <span className="inline-flex items-center rounded-full bg-sky-100 dark:bg-sky-900/30 px-2 py-0.5 text-xs font-semibold text-sky-700 dark:text-sky-300">Draft</span>
                                                    )}
                                                </td>
                                                <td className="px-4 py-4">
                                                    <div className="flex items-center justify-center gap-2">
                                                        <button
                                                            onClick={() => handleDownloadSlip(employee)}
                                                            className="inline-flex items-center justify-center gap-1 rounded-lg bg-gradient-to-r from-indigo-500 to-indigo-600 hover:from-indigo-600 hover:to-indigo-700 px-3 py-1.5 text-xs font-semibold text-white shadow-md shadow-indigo-500/20 transition-all duration-200 hover:shadow-lg hover:shadow-indigo-500/30 hover:scale-105 active:scale-95"
                                                        >
                                                            <Download className="size-3" />
                                                            Slip
                                                        </button>
                                                    </div>
                                                </td>
                                            </tr>
                                        </>
                                    ))
                                )}
                            </tbody>
                        </table>
                    </div>

                    {employeesWithPayroll.length > 0 && (
                        <div className="flex flex-col sm:flex-row items-center justify-between gap-4 px-6 py-4 bg-sky-50/50 dark:bg-gray-800/30 border-t border-gray-200 dark:border-gray-800">
                            <div className="text-sm text-gray-600 dark:text-gray-400">
                                Menampilkan <span className='font-bold text-sky-600 dark:text-sky-400'>{employeesWithPayroll.length}</span> karyawan dengan payroll
                            </div>
                        </div>
                    )}
                </div>
            </div>
        </AppLayout>
    );
}
