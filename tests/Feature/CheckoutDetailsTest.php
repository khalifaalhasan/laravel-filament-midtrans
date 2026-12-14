<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Event;
use App\Models\Order;
use App\Models\TicketType;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CheckoutDetailsTest extends TestCase
{
    use RefreshDatabase;

    private User $buyer;

    private TicketType $regular;

    private TicketType $bundle;

    protected function setUp(): void
    {
        parent::setUp();
        $event = Event::factory()->published()->create();
        $this->regular = TicketType::factory()->for($event)->create(['name' => 'Normal - Festival', 'price' => 185000, 'quota' => 20]);
        $this->bundle = TicketType::factory()->for($event)->create(['name' => 'Bundle Duo', 'price' => 300000, 'quota' => 20, 'bundle_size' => 2]);
        $this->buyer = User::factory()->create(['name' => 'Pembeli', 'phone' => '+6281200000000']);
    }

    private function order(): Order
    {
        return app(OrderService::class)->reserve($this->buyer, [$this->regular->id => 1, $this->bundle->id => 1]);
    }

    private function person(array $overrides = []): array
    {
        return ['name' => 'Budi Santoso', 'email' => 'budi@contoh.com', 'phone' => '0812 3456 7890', ...$overrides];
    }

    public function test_page_shows_one_holder_form_per_seat_and_prefills_buyer(): void
    {
        $order = $this->order();

        $this->actingAs($this->buyer)->get(route('checkout.details', $order))
            ->assertOk()
            ->assertSee('Batas Waktu Tersisa')
            ->assertSee('Data Pemesan')
            ->assertSee('Detail Pesanan - 3')
            ->assertDontSee('Detail Pesanan - 4')
            ->assertSee('Samakan dengan detail pemesan')
            ->assertSee('Pembeli')
            ->assertSee('Total Bayar')
            ->assertSee('Rp485.000');
    }

    public function test_saves_buyer_and_holders_then_copies_holders_to_tickets_when_paid(): void
    {
        $order = $this->order();

        $this->actingAs($this->buyer)->post(route('checkout.details.store', $order), [
            'buyer' => $this->person(),
            'attendees' => [
                $this->person(['gender' => 'L']),
                $this->person(['name' => 'Siti', 'gender' => 'P']),
                $this->person(['name' => 'Ani', 'gender' => 'P']),
            ],
        ])->assertSessionHasNoErrors()->assertRedirect(route('checkout.payment', $order));

        $order->refresh();
        $this->assertSame('Budi Santoso', $order->buyer_name);
        // Email and WhatsApp come from the account, not from the submitted form.
        $this->assertSame($this->buyer->email, $order->buyer_email);
        $this->assertSame('+6281200000000', $order->buyer_phone);
        $this->assertNull($order->buyer_id_number);

        app(OrderService::class)->transition($order, OrderStatus::Paid);
        $holders = $order->tickets()->orderBy('id')->get();
        $this->assertSame(['Budi Santoso', 'Siti', 'Ani'], $holders->pluck('holder_name')->all());
        $this->assertSame(['L', 'P', 'P'], $holders->pluck('holder_gender')->all());
        $this->assertSame([$this->regular->id, $this->bundle->id, $this->bundle->id], $holders->pluck('ticket_type_id')->all());
        $this->assertSame('+6281234567890', $holders[2]->holder_phone);
    }

    public function test_holders_are_validated_and_holder_count_must_match(): void
    {
        $order = $this->order();

        $this->actingAs($this->buyer)->post(route('checkout.details.store', $order), [
            'buyer' => $this->person(['name' => '']),
            'attendees' => [$this->person(['gender' => 'L'])],
        ])->assertSessionHasErrors(['buyer.name', 'attendees']);

        $this->post(route('checkout.details.store', $order), [
            'buyer' => $this->person(),
            'attendees' => array_fill(0, 3, $this->person(['gender' => 'X', 'phone' => '021555'])),
        ])->assertSessionHasErrors(['attendees.0.gender', 'attendees.0.phone']);
    }

    public function test_buyer_without_phone_on_account_fills_it_once_and_it_is_saved_to_the_account(): void
    {
        $this->buyer->update(['phone' => null]);
        $order = $this->order();

        $this->actingAs($this->buyer)->post(route('checkout.details.store', $order), [
            'buyer' => $this->person(['phone' => '']),
            'attendees' => array_fill(0, 3, $this->person(['gender' => 'L'])),
        ])->assertSessionHasErrors(['buyer.phone']);

        $this->post(route('checkout.details.store', $order), [
            'buyer' => $this->person(['phone' => '0812 9999 8888']),
            'attendees' => array_fill(0, 3, $this->person(['gender' => 'L'])),
        ])->assertSessionHasNoErrors();

        $this->assertSame('+6281299998888', $this->buyer->fresh()->phone);
        $this->assertSame('+6281299998888', $order->fresh()->buyer_phone);
    }

    public function test_expired_reservation_is_released_and_sent_back_to_step_one(): void
    {
        $order = $this->order();
        $order->update(['expires_at' => now()->subMinute()]);

        $this->actingAs($this->buyer)->get(route('checkout.details', $order))
            ->assertRedirect(route('checkout.tickets', $order->event))
            ->assertSessionHasErrors('quantities');

        $this->assertSame(OrderStatus::Expired, $order->refresh()->status);
        $this->assertSame([0, 0], [$this->regular->refresh()->sold, $this->bundle->refresh()->sold]);
    }

    public function test_back_button_cancels_and_releases(): void
    {
        $order = $this->order();

        $this->actingAs($this->buyer)->post(route('checkout.cancel', $order))->assertRedirect(route('checkout.tickets', $order->event));

        $this->assertSame(OrderStatus::Cancelled, $order->refresh()->status);
        $this->assertSame(0, $this->bundle->refresh()->sold);
    }

    public function test_other_users_cannot_open_or_change_the_order(): void
    {
        $order = $this->order();
        $this->actingAs(User::factory()->withRole('ceo')->create());

        $this->get(route('checkout.details', $order))->assertForbidden();
        $this->post(route('checkout.cancel', $order))->assertForbidden();
        $this->assertSame(OrderStatus::Pending, $order->refresh()->status);
    }
}
