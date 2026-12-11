<?php

namespace App\Services\Barbershop;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

/**
 * Minimal client for a self-hosted Evolution API v2.3.x (Baileys): only what the appointment
 * notices need. Each barbershop is one instance; Tribio only creates it, shows its QR, reads its
 * state and sends text. It never reads chats or contacts.
 */
class EvolutionClient
{
    public function configured(): bool
    {
        return filled(config('services.evolution.url')) && filled(config('services.evolution.key'));
    }

    /** Creates the instance with everything that isn't sending turned off. Returns the QR (base64 image) if ready. */
    public function create(string $instance): ?string
    {
        $response = $this->http()->post('/instance/create', [
            'instanceName'    => $instance,
            'integration'     => 'WHATSAPP-BAILEYS',
            'qrcode'          => true,
            'groupsIgnore'    => true,
            'alwaysOnline'    => false,   // "online" on the server silences the barber's phone notifications
            'readMessages'    => false,   // never mark the barber's chats as read
            'readStatus'      => false,
            'syncFullHistory' => false,   // no chat history
            'rejectCall'      => false,
        ])->throw();

        return $this->qrFrom($response->json('qrcode')) ?? $this->qr($instance);
    }

    public function qr(string $instance): ?string
    {
        return $this->qrFrom($this->http()->get('/instance/connect/' . rawurlencode($instance))->json());
    }

    /** open | connecting | close | missing (the instance no longer exists) */
    public function state(string $instance): string
    {
        $response = $this->http()->get('/instance/connectionState/' . rawurlencode($instance));
        if ($response->notFound()) {
            return 'missing';
        }
        $response->throw();

        return (string) ($response->json('instance.state') ?: 'close');
    }

    /** The linked number (digits), once the QR was scanned. */
    public function owner(string $instance): ?string
    {
        $rows = $this->http()->get('/instance/fetchInstances', ['instanceName' => $instance])->throw()->json();
        $row = is_array($rows) ? ($rows[0] ?? $rows) : [];
        $jid = $row['ownerJid'] ?? ($row['instance']['owner'] ?? null);

        return $jid ? (preg_replace('/\D+/', '', strtok((string) $jid, '@:')) ?: null) : null;
    }

    /** @throws RequestException */
    public function sendText(string $instance, string $number, string $text, int $typingMs = 2000): array
    {
        return $this->http()->post('/message/sendText/' . rawurlencode($instance), [
            'number'      => $number,
            'text'        => $text,
            'delay'       => $typingMs,   // shows "escribiendo…" before the message, like a person
            'linkPreview' => false,
        ])->throw()->json() ?? [];
    }

    /** Unlinks the device from the barber's phone and removes the instance. Best effort. */
    public function remove(string $instance): void
    {
        foreach (['/instance/logout/', '/instance/delete/'] as $path) {
            try {
                $this->http()->delete($path . rawurlencode($instance));
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    private function qrFrom(mixed $data): ?string
    {
        $base64 = is_array($data) ? ($data['base64'] ?? ($data['qrcode']['base64'] ?? null)) : null;

        return is_string($base64) && str_starts_with($base64, 'data:image') ? $base64 : null;
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('services.evolution.url'), '/'))
            ->withHeaders(['apikey' => (string) config('services.evolution.key')])
            ->acceptJson()->asJson()->timeout(20)->connectTimeout(5);
    }
}
