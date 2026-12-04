<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\PayrollService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;

class PayrollController extends Controller
{
    public function __construct(private PayrollService $payroll)
    {
    }

    public function show(Request $request, User $user)
    {
        $date = $this->period($request, $user);
        $bulan = $date->format('Y-m');
        $salary = $user->salary;
        $record = $user->payrolls()->forPeriod($bulan)->first();
        abort_if(!$salary?->aktif && !$record?->details, 404);

        $isPaid = $salary->isPaidFor($bulan);
        $paidAt = $record ? $record->paid_at : ($isPaid ? $salary->paid_at : null);
        $payer = $record ? $record->payer : ($isPaid ? $salary->payer : null);
        $periode = $date->translatedFormat('F Y');

        return view('admin.gaji.detail', $this->payroll->forPeriod($user, $date) + compact(
            'user', 'salary', 'periode', 'bulan', 'isPaid', 'paidAt', 'payer'
        ));
    }

    public function pay(Request $request, User $user)
    {
        $date = $this->period($request, $user);
        $periode = $date->translatedFormat('F Y');
        $data = $this->payroll->pay($user, $date, $request->user()->id);
        $salary = $user->salary;
        $pdf = Pdf::loadView('admin.gaji.slip-pdf', $data + compact('user', 'salary', 'periode'));

        Mail::send('emails.slip-gaji', compact('user', 'periode'), function ($message) use ($user, $pdf, $periode) {
            $message->to($user->email)
                ->subject("Slip Gaji {$periode}")
                ->attachData($pdf->output(), "Slip-Gaji-{$periode}.pdf");
        });

        return redirect()->route('admin.gaji', ['bulan' => $date->format('Y-m')])
            ->with('success', 'Gaji berhasil dibayar & slip dikirim.');
    }

    public function exportPdf(Request $request, User $user)
    {
        $date = $this->period($request, $user);
        $salary = $user->salary;
        abort_if(!$salary?->aktif && !$user->payrolls()->forPeriod($date->format('Y-m'))->whereNotNull('details')->exists(), 404);
        $periode = $date->translatedFormat('F Y');

        return Pdf::loadView('admin.gaji.slip-pdf', $this->payroll->forPeriod($user, $date) + compact('user', 'salary', 'periode'))
            ->stream('Slip-Gaji-'.$user->id.'-'.$date->format('Y-m').'.pdf');
    }

    private function period(Request $request, User $user): Carbon
    {
        abort_unless($user->isKaryawan(), 403);
        $validated = $request->validate(['bulan' => ['sometimes', 'required', 'date_format:Y-m']]);

        return Carbon::createFromFormat('!Y-m', $validated['bulan'] ?? $user->employment_ended_on?->format('Y-m') ?? now()->format('Y-m'));
    }
}
