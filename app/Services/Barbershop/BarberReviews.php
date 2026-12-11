<?php

namespace App\Services\Barbershop;

use App\Models\Appointment;
use App\Models\ProductReview;
use App\Models\Store;
use App\Models\User;
use App\Services\Reviews\ProductReviewService;

/**
 * Reviews of a barbershop, reusing the store's reviews (and their dashboard: hide, reply). Only a
 * customer whose appointment was attended can write one, once per appointment, up to 60 days later.
 */
class BarberReviews
{
    public const WINDOW_DAYS = 60;

    public function __construct(private ProductReviewService $reviews)
    {
    }

    /** The latest attended appointment of this customer that still waits for their opinion. */
    public function pendingFor(Store $store, ?User $user): ?Appointment
    {
        if (!$user) {
            return null;
        }

        return Appointment::where('store_id', $store->id)->where('user_id', $user->id)
            ->where('status', Appointment::COMPLETED)->where('ends_at', '>=', now()->subDays(self::WINDOW_DAYS))
            ->whereDoesntHave('review')->latest('starts_at')->first();
    }

    public function submit(User $user, Appointment $appointment, int $rating, ?string $comment): ProductReview
    {
        if ((int) $appointment->user_id !== (int) $user->id || $appointment->status !== Appointment::COMPLETED) {
            throw new BookingException('Solo puedes opinar sobre una cita a la que asististe.');
        }
        if ($appointment->ends_at->lt(now()->subDays(self::WINDOW_DAYS))) {
            throw new BookingException('Pasó mucho tiempo desde esta cita para dejar una reseña.');
        }
        if ($appointment->review()->exists()) {
            throw new BookingException('Ya dejaste tu reseña de esta cita. ¡Gracias!');
        }

        return ProductReview::create([
            'store_id'       => $appointment->store_id,
            'user_id'        => $user->id,
            'appointment_id' => $appointment->id,
            'reviewer_name'  => ProductReview::publicNameFor($user->name),
            'rating'         => max(1, min(5, $rating)),
            'comment'        => $this->reviews->cleanText($comment, 1000),
            'status'         => ProductReview::STATUS_PUBLISHED,
        ]);
    }

    /** Average, count and the latest published reviews for the page. */
    public function summary(Store $store, int $limit = 6): array
    {
        $published = ProductReview::where('store_id', $store->id)->whereNotNull('appointment_id')->published();
        $count = (clone $published)->count();

        return [
            'count'   => $count,
            'average' => $count ? round((float) (clone $published)->avg('rating'), 1) : null,
            'latest'  => (clone $published)->with('appointment:id,service_name')->latest()->limit($limit)->get()
                ->map(fn (ProductReview $r) => [
                    'name'    => $r->reviewer_name,
                    'rating'  => $r->rating,
                    'comment' => $r->comment,
                    'service' => $r->appointment?->service_name,
                    'reply'   => $r->store_reply,
                    'date'    => $r->created_at->locale('es')->isoFormat('MMM YYYY'),
                ])->all(),
        ];
    }
}
