<?php

namespace Tests\Feature;

use App\Models\Reservation;
use App\Models\RestaurantTable;

/** Audit area 8: booking validation and seating a booking that changed state meanwhile. */
class Audit8ReservationsTest extends PosApiTestCase
{
    private function h_call(string $method, string $url, array $body = [], string $as = 'Kerry')
    {
        return $this->signIn($as)->withHeaders(['Idempotency-Key' => uniqid('k', true)])->json($method, $url, $body);
    }

    private function booking(array $over = []): array
    {
        return $over + ['kind' => 'reservation', 'starts_at' => now()->addHours(3)->toDateTimeString(), 'guests' => 4, 'customer_name' => 'Araya', 'phone' => '0700', 'table_ids' => []];
    }

    public function test_a_bad_date_is_a_validation_error_not_a_server_error(): void
    {
        $this->h_call('POST', '/api/reservations', $this->booking(['starts_at' => 'not a date']))
            ->assertStatus(422);
    }

    public function test_a_zero_length_booking_cannot_sneak_past_the_clash_check(): void
    {
        $t = RestaurantTable::first()->id;
        $at = now()->addDay()->setTime(20, 0)->toDateTimeString();
        $this->h_call('POST', '/api/reservations', $this->booking(['table_ids' => [$t], 'starts_at' => $at]))->assertStatus(201);
        $this->h_call('POST', '/api/reservations', $this->booking(['customer_name' => 'Zero', 'table_ids' => [$t], 'starts_at' => $at, 'duration_minutes' => 0]))
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');   // a zero length is refused outright, so it can never slip past the clash check
    }

    public function test_a_canceled_booking_cannot_be_seated_and_is_left_untouched(): void
    {
        $t = RestaurantTable::first()->id;
        $id = $this->h_call('POST', '/api/reservations', $this->booking())->assertStatus(201)->json('reservation.id');
        $this->h_call('POST', "/api/reservations/$id/cancel", ['reason' => 'changed plans'])->assertOk();

        $this->h_call('POST', "/api/host/reservations/$id/seat", ['table_ids' => [$t]])
            ->assertStatus(409)->assertJsonPath('code', 'RESERVATION_LOCKED');

        $r = Reservation::findOrFail($id);
        $this->assertSame('canceled', $r->status);
        $this->assertEmpty($r->table_ids);
        $this->assertNull($r->arrived_at);
    }
}
