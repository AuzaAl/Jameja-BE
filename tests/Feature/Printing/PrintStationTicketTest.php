<?php

use App\Enums\Station;
use App\Events\OrderStatusChanged;
use App\Events\OrderSubmitted;
use App\Events\StationOrderTicket;
use App\Events\TableStatusChanged;
use App\Jobs\PrintStationTicket;
use App\Models\DiningTable;
use App\Models\Menu;
use App\Models\MenuCategory;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Outlet;
use App\Services\Orders\OrderService;
use App\Services\Printing\TicketPrinter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'printing.enabled' => true,
        'printing.queue' => 'printing',
        'printing.agent_url' => 'http://print-agent.test/print',
        'printing.timeout' => 5,
    ]);

    Event::fake([
        OrderSubmitted::class,
        StationOrderTicket::class,
        OrderStatusChanged::class,
        TableStatusChanged::class,
    ]);

    Queue::fake();

    $this->outlet = Outlet::factory()->create();
    $this->table = DiningTable::factory()->for($this->outlet)->create();

    $this->kitchenMenu = Menu::factory()->create([
        'menu_category_id' => MenuCategory::factory()->create(['station' => Station::Kitchen])->id,
    ]);
    $this->barMenu = Menu::factory()->create([
        'menu_category_id' => MenuCategory::factory()->create(['station' => Station::Bar])->id,
    ]);
});

it('queues one station ticket job per station after creating an order', function () {
    app(OrderService::class)->create(
        table: $this->table,
        openedBy: null,
        openedVia: 'qr',
        items: [
            ['menu_id' => $this->kitchenMenu->id, 'quantity' => 2],
            ['menu_id' => $this->barMenu->id, 'quantity' => 1],
        ],
    );

    Queue::assertPushedOn('printing', PrintStationTicket::class);
    Queue::assertPushed(PrintStationTicket::class, 2);
    Queue::assertPushed(PrintStationTicket::class, fn (PrintStationTicket $job): bool => $job->station === Station::Kitchen->value);
    Queue::assertPushed(PrintStationTicket::class, fn (PrintStationTicket $job): bool => $job->station === Station::Bar->value);
});

it('does not queue print jobs when the print agent is disabled', function () {
    config(['printing.enabled' => false]);

    app(OrderService::class)->create(
        table: $this->table,
        openedBy: null,
        openedVia: 'qr',
        items: [
            ['menu_id' => $this->kitchenMenu->id, 'quantity' => 1],
        ],
    );

    Queue::assertNotPushed(PrintStationTicket::class);
});

it('posts the station ticket payload to the print agent with auth', function () {
    Http::fake();
    config(['printing.agent_token' => 'print-secret']);

    $order = Order::factory()->create([
        'outlet_id' => $this->outlet->id,
        'dining_table_id' => $this->table->id,
    ]);

    $item = OrderItem::factory()->create([
        'order_id' => $order->id,
        'menu_id' => $this->kitchenMenu->id,
        'station' => Station::Kitchen,
        'quantity' => 2,
    ]);

    (new PrintStationTicket($order->id, Station::Kitchen->value, [$item->id]))
        ->handle(app(TicketPrinter::class));

    Http::assertSent(function (Request $request) use ($order, $item): bool {
        return $request->url() === 'http://print-agent.test/print'
            && $request->hasHeader('Idempotency-Key')
            && $request->hasHeader('Authorization', 'Bearer print-secret')
            && $request['type'] === 'station_ticket'
            && $request['station']['value'] === Station::Kitchen->value
            && $request['order']['id'] === $order->id
            && $request['items'][0]['id'] === $item->id
            && $request['items'][0]['quantity'] === 2;
    });
});

it('logs a permanent print failure with ticket context', function () {
    Log::spy();

    (new PrintStationTicket(42, Station::Kitchen->value, [101, 102]))
        ->failed(new RuntimeException('agent down'));

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context): bool => $message === 'Print station ticket failed.'
            && $context['order_id'] === 42
            && $context['station'] === Station::Kitchen->value
            && $context['item_ids'] === [101, 102]
            && $context['error'] === 'agent down');
});

it('skips the print agent when printing is disabled at job execution time', function () {
    Http::fake();
    config(['printing.enabled' => false]);

    $order = Order::factory()->create([
        'outlet_id' => $this->outlet->id,
        'dining_table_id' => $this->table->id,
    ]);

    $item = OrderItem::factory()->create([
        'order_id' => $order->id,
        'menu_id' => $this->kitchenMenu->id,
        'station' => Station::Kitchen,
    ]);

    (new PrintStationTicket($order->id, Station::Kitchen->value, [$item->id]))
        ->handle(app(TicketPrinter::class));

    Http::assertNothingSent();
});

it('strips ASCII C0 and DEL control characters from station ticket payloads', function () {
    Http::fake();

    $this->table->forceFill(['name' => "Meja\x1B4"])->save();
    $order = Order::factory()->create([
        'outlet_id' => $this->outlet->id,
        'dining_table_id' => $this->table->id,
        'notes' => "Antar\x1B[2JCepat\x07\nBar",
    ]);

    $item = OrderItem::factory()->create([
        'order_id' => $order->id,
        'menu_id' => $this->kitchenMenu->id,
        'menu_name' => "Ayam\x1DBakar",
        'station' => Station::Kitchen,
        'notes' => "Pedas\x00\x7F",
    ]);

    (new PrintStationTicket($order->id, Station::Kitchen->value, [$item->id]))
        ->handle(app(TicketPrinter::class));

    Http::assertSent(function (Request $request): bool {
        return $request['order']['notes'] === 'Antar[2JCepat Bar'
            && $request['order']['table']['name'] === 'Meja4'
            && $request['items'][0]['menu_name'] === 'AyamBakar'
            && $request['items'][0]['notes'] === 'Pedas';
    });
});
