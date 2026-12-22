<?php

namespace App\Http\Controllers;

use App\Models\Appointment;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The customer's screenshot of a Yape / Plin / transfer. Reached only through a signed link that
 * expires in minutes (DepositPayments::proofUrl), shown to the barbershop in the panel and the app.
 */
class DepositProofController extends Controller
{
    public function show(string $cita): StreamedResponse
    {
        $appointment = Appointment::findOrFail((int) $cita);
        $path = $appointment->deposit_proof_path;
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, [
            'Cache-Control'          => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition'    => 'inline',
        ]);
    }
}
