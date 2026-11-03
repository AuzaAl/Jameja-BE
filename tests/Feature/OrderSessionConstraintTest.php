<?php

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\DiningTable;
use App\Models\Order;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('rejects a second active order on the same table', function () {
    $table = DiningTable::factory()->create();

    Order::factory()->pending()->create([
        'dining_table_id' => $table->id,
        'outlet_id' => $table->outlet_id,
    ]);

    expect(fn () => Order::factory()->preparing()->create([
        'dining_table_id' => $table->id,
        'outlet_id' => $table->outlet_id,
    ]))->toThrow(UniqueConstraintViolationException::class);
});

it('allows a new order once the previous one reaches a terminal status', function () {
    $table = DiningTable::factory()->create();

    $first = Order::factory()->paid()->create([
        'dining_table_id' => $table->id,
        'outlet_id' => $table->outlet_id,
    ]);

    expect($first->status)->toBe(OrderStatus::Paid)
        ->and($first->status->isTerminal())->toBeTrue();

    $second = Order::factory()->pending()->create([
        'dining_table_id' => $table->id,
        'outlet_id' => $table->outlet_id,
    ]);

    expect($second->id)->not->toBe($first->id);
});

it('treats pending through served as an active session and paid/cancelled as terminal', function () {
    expect(OrderStatus::activeValues())->toBe([
        'pending', 'preparing', 'ready', 'served',
    ])
        ->and(OrderStatus::terminalValues())->toBe(['paid', 'cancelled'])
        ->and(OrderStatus::Paid->isActive())->toBeFalse()
        ->and(OrderStatus::Pending->isActive())->toBeTrue()
        ->and(OrderStatus::Cancelled->isTerminal())->toBeTrue();
});

it('exposes the active order relation on a dining table', function () {
    $table = DiningTable::factory()->create();

    $active = Order::factory()->preparing()->create([
        'dining_table_id' => $table->id,
        'outlet_id' => $table->outlet_id,
    ]);

    Order::factory()->paid()->create([
        'dining_table_id' => $table->id,
        'outlet_id' => $table->outlet_id,
    ]);

    expect($table->activeOrder()->first()?->id)->toBe($active->id)
        ->and($table->orders()->count())->toBe(2);
});

it('defaults a new order to pending and unpaid', function () {
    $order = Order::factory()->create();

    expect($order->status)->toBe(OrderStatus::Pending)
        ->and($order->payment_status)->toBe(PaymentStatus::Unpaid)
        ->and($order->total_amount)->toBe($order->subtotal - $order->discount_amount);
});

it('keeps total_amount consistent when a discount is applied', function () {
    $order = Order::factory()->withDiscount(10_000)->create([
        'subtotal' => 100_000,
        'discount_amount' => 0,
        'total_amount' => 100_000,
    ]);

    $order->discount_amount = 10_000;
    $order->recalculate();
    $order->save();

    expect($order->fresh()->total_amount)->toBe(90_000);
});
