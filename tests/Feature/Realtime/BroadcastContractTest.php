<?php

use App\Enums\DiningTableStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\Station;
use App\Events\CashierPaymentReceived;
use App\Events\OrderStatusChanged;
use App\Events\OrderSubmitted;
use App\Events\PaymentStatusChanged;
use App\Events\StationOrderTicket;
use App\Events\TableStatusChanged;
use App\Events\WaiterOrderReady;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\Payment;
use App\Support\RealtimeChannels;

it('uses the canonical realtime channel names', function () {
    $order = new Order(['outlet_id' => 1]);
    $table = new DiningTable(['outlet_id' => 1]);
    $paymentChannels = array_map(
        fn ($channel): string => $channel->name,
        (new PaymentStatusChanged(
            $order,
            new Payment,
            PaymentStatus::Pending,
            PaymentStatus::Paid,
        ))->broadcastOn(),
    );

    expect(RealtimeChannels::orders(1))->toBe('outlet.1.orders')
        ->and(RealtimeChannels::tables(1))->toBe('outlet.1.tables')
        ->and(RealtimeChannels::cashier(1))->toBe('outlet.1.cashier')
        ->and(RealtimeChannels::waiter(1))->toBe('outlet.1.waiter')
        ->and(RealtimeChannels::station(1, Station::Kitchen))->toBe('outlet.1.kds.kitchen')
        ->and(RealtimeChannels::station(1, Station::Bar))->toBe('outlet.1.kds.bar')
        ->and((new CashierPaymentReceived($order, new Payment))->broadcastOn()[0]->name)
        ->toBe('private-outlet.1.cashier')
        ->and((new WaiterOrderReady($order))->broadcastOn()[0]->name)
        ->toBe('private-outlet.1.waiter')
        ->and((new OrderSubmitted($order))->broadcastOn()[0]->name)->toBe('private-outlet.1.orders')
        ->and((new StationOrderTicket($order, Station::Kitchen, []))->broadcastOn()[0]->name)
        ->toBe('private-outlet.1.kds.kitchen')
        ->and((new TableStatusChanged($table, DiningTableStatus::Available))->broadcastOn()[0]->name)
        ->toBe('private-outlet.1.tables')
        ->and($paymentChannels)->toBe([
            'private-outlet.1.orders',
            'private-outlet.1.tables',
        ]);
});

it('isolates realtime, printing, and default workers in horizon', function () {
    expect(config('horizon.defaults.supervisor-realtime.queue'))->toBe([config('realtime.queue')])
        ->and(config('horizon.defaults.supervisor-printing.queue'))->toBe([config('printing.queue')])
        ->and(config('horizon.defaults.supervisor-default.queue'))->toBe(['default']);
});

it('queues every realtime event on the realtime queue', function () {
    config(['realtime.queue' => 'realtime']);

    $order = new Order(['outlet_id' => 1]);
    $table = new DiningTable(['outlet_id' => 1]);

    $events = [
        new OrderSubmitted($order),
        new StationOrderTicket($order, Station::Kitchen, []),
        new OrderStatusChanged($order, OrderStatus::New),
        new TableStatusChanged($table, DiningTableStatus::Available),
        new PaymentStatusChanged($order, new Payment, PaymentStatus::Pending, PaymentStatus::Paid),
        new CashierPaymentReceived($order, new Payment),
        new WaiterOrderReady($order),
    ];

    foreach ($events as $event) {
        expect($event->broadcastQueue())->toBe('realtime')
            ->and($event->afterCommit)->toBeTrue();
    }
});
