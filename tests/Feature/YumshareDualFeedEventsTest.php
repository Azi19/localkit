<?php

namespace Tests\Feature;

use App\Console\Commands\LocalkitListen;
use App\Events\DeviceActivity;
use App\Jobs\SetProperty;
use App\Models\Device;
use App\Models\History;
use App\MQTT\Broker;
use App\Petkit\DeviceStates;
use Carbon\Carbon;
use Illuminate\Console\OutputStyle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Mockery;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\TestCase;

class YumshareDualFeedEventsTest extends TestCase
{
    use RefreshDatabase;

    private Device $device;
    private LocalkitListen $listener;
    private array $acks = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.enable.homeassistant' => false, 'app.timezone' => 'Asia/Krasnoyarsk']);
        $this->travelTo(Carbon::parse('2026-12-29 12:05:23', 'Asia/Krasnoyarsk'));
        Bus::fake([SetProperty::class]);
        Event::fake([DeviceActivity::class]);
        $broker = Mockery::mock(Broker::class);
        $broker->shouldReceive('send')->andReturnUsing(function ($message) {
            $this->acks[] = $message->getTopic();
        });
        $this->app->instance('mqtt.devices', $broker);
        $this->device = Device::create(['serial_number' => 'TEST', 'device_type' => 'd4sh', 'firmware' => '916', 'mac' => 'aa', 'bt_mac' => 'bb', 'ap_mac' => 'cc', 'chip_id' => 'chip', 'timezone' => 7, 'locale' => 'Asia/Krasnoyarsk', 'secret' => 'test', 'mqtt_subdomain' => 'localkit'])->refresh();
        $this->device->update(['configuration' => $this->device->definition()->resetConfiguration()]);
        $this->listener = new LocalkitListen;
        $this->listener->setLaravel($this->app);
        $this->listener->setOutput(new OutputStyle(new ArrayInput([]), new NullOutput));
    }

    private function send(string $kind, string $eventId, string $mqttId, array $content): void
    {
        $topic = sprintf('/sys/%s/%s/thing/event/feed_%s/post', $this->device->productKey(), $this->device->deviceName(), $kind);
        $this->listener->handleMessage($topic, json_encode([
            'id' => $mqttId, 'version' => '1.0', 'sys' => ['ack' => 1],
            'params' => ['event_id' => $eventId, 'timestamp' => now()->timestamp, 'content' => json_encode($content), 'state' => json_encode(['bowl' => -1, 'door' => 1, 'food1' => 2, 'food2' => 2, 'feeding' => $kind === 'start' ? 2 : 0])],
        ]));
        $this->assertSame($topic.'_reply', end($this->acks));
    }

    private function completion(int $at): array
    {
        return ['id' => 'n_66000', 'manual' => 0, 'start_time' => $at - 4, 'completed_at' => $at, 'real_amount1' => 0, 'real_amount2' => 2, 'result' => 0, 'err_code' => 0];
    }

    public function test_late_start_does_not_replace_completed_result(): void
    {
        $at = now()->timestamp;
        $this->send('over', 'test_'.$at, '1', $this->completion($at));
        $this->send('start', 'test_'.$at, '2', ['id' => 'n_66000', 'manual' => 0]);
        $this->assertSame(2, History::sole()->parameters['real_amount2'] ?? null);
        $this->assertSame(0, History::sole()->parameters['result'] ?? null);
        $this->assertSame($at, History::sole()->parameters['completed_at'] ?? null);
    }

    public function test_late_start_does_not_restore_working_state(): void
    {
        $at = now()->timestamp;
        $this->send('over', 'test_'.$at, '1', $this->completion($at));
        $this->assertSame(DeviceStates::IDLE->value, $this->device->fresh()->working_state);
        $this->send('start', 'test_'.$at, '2', ['id' => 'n_66000']);
        $this->assertSame(DeviceStates::IDLE->value, $this->device->fresh()->working_state);
    }

    public function test_retransmissions_publish_once_but_different_events_publish_separately(): void
    {
        $at = now()->timestamp;
        $this->send('over', 'test_'.$at, '1', $this->completion($at));
        $this->send('over', 'test_'.$at, '2', $this->completion($at));
        $this->send('over', 'test_'.($at - 60), '3', $this->completion($at - 60));
        Event::assertDispatchedTimes(DeviceActivity::class, 2);
        $this->assertSame(2, History::count());
    }

    public function test_delayed_completion_is_recorded_but_not_notified(): void
    {
        $at = now()->subHours(17)->timestamp;
        $this->send('over', 'test_'.$at, '1', $this->completion($at));
        Event::assertNotDispatched(DeviceActivity::class);
        $this->assertSame(2, History::sole()->parameters['real_amount2']);
    }

    public function test_delayed_completion_uses_actual_local_time_without_start(): void
    {
        $at = Carbon::parse('2026-12-28 18:20:09', 'Asia/Krasnoyarsk')->timestamp;
        $this->send('over', 'test_'.$at, '1', $this->completion($at));
        $this->assertSame('2026-12-28 18:20:05', History::sole()->getRawOriginal('created_at'));
    }

    public function test_regular_start_then_completion_preserves_portions_and_state(): void
    {
        $at = now()->timestamp;
        $this->send('start', 'test_'.$at, '1', ['id' => 'n_66000']);
        $this->assertSame(DeviceStates::WORKING->value, $this->device->fresh()->working_state);
        $this->send('over', 'test_'.$at, '2', $this->completion($at));
        $this->assertSame(DeviceStates::IDLE->value, $this->device->fresh()->working_state);
        $this->assertSame(2, History::sole()->parameters['real_amount2']);
        Event::assertDispatchedTimes(DeviceActivity::class, 1);
    }
}
