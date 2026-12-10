<?php

namespace App\Services\Barbershop;

/** A booking that cannot be made; the message is safe to show to the customer or the barber. */
class BookingException extends \RuntimeException
{
}
