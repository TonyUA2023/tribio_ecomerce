<?php

namespace App\Http\Controllers\Dashboard\Barbershop;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Services\Barbershop\LinkedWhatsapp;
use App\Services\Team\TeamAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * The barber links their own WhatsApp (QR, like WhatsApp Web) for two appointment notices.
 * Only the owner of the business can link or unlink it: it is their personal number.
 */
class LinkedWhatsappController extends Controller
{
    public function __construct(private LinkedWhatsapp $linked)
    {
    }

    private function business(): Store
    {
        $store = Auth::user()->currentStore();
        abort_unless($this->linked->available(), 404);
        abort_unless(app(TeamAccess::class)->roleIn(Auth::user(), $store) === 'owner', 403, 'Solo el dueño del negocio puede vincular su WhatsApp.');

        return $store;
    }

    /** Polled by the QR window: the link's state and, while waiting, the current QR. */
    public function show()
    {
        $link = $this->linked->linkFor($this->business());
        if (!$link) {
            return response()->json(['status' => null]);
        }
        $link = $this->linked->refresh($link);
        $qr = null;
        if ($link->status === \App\Models\BarberWhatsappLink::PENDING) {
            try {
                $qr = $this->linked->qr($link);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return response()->json([
            'status' => $link->status,
            'phone'  => $link->phone,
            'qr'     => $qr,
            'error'  => $link->last_error,
        ]);
    }

    public function store(Request $request)
    {
        $store = $this->business();
        $request->validate(['accept' => 'accepted'], ['accept.accepted' => 'Debes aceptar las condiciones para vincular tu WhatsApp.']);

        try {
            $this->linked->start($store, Auth::user());
        } catch (\Throwable $e) {
            report($e);

            return back()->withErrors(['linked' => 'No pudimos abrir la conexión con WhatsApp. Inténtalo en unos minutos.']);
        }

        return redirect()->route('dashboard.barberia.horario.edit')->with('linking', true);
    }

    public function destroy()
    {
        if ($link = $this->linked->linkFor($this->business())) {
            $this->linked->disconnect($link);
        }

        return redirect()->route('dashboard.barberia.horario.edit')->with('success', 'Tu WhatsApp quedó desvinculado. Ya no se enviarán avisos desde tu número.');
    }
}
