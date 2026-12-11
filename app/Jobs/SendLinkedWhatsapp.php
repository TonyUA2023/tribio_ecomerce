<?php

namespace App\Jobs;

use App\Services\Barbershop\LinkedWhatsapp;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** One appointment notice from the barber's own WhatsApp (Evolution API). Outages are retried. */
class SendLinkedWhatsapp implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public array $backoff = [60, 180];

    public function __construct(public int $appointmentId, public string $kind)
    {
    }

    public function handle(LinkedWhatsapp $linked): void
    {
        $linked->deliver($this->appointmentId, $this->kind);
    }
}
