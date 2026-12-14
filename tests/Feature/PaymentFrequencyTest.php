<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\Payment;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PaymentFrequencyTest extends TestCase
{
    use RefreshDatabase;

    private User $company;
    private User $driver;
    private Vehicle $vehicle;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-10 18:30:00'); // a Thursday
        DB::connection()->getPdo()->sqliteCreateFunction('TIME_FORMAT', fn ($time, $format) => $time);

        $this->company = User::factory()->create(['role' => 'company', 'api_token' => 'company-token']);
        $this->driver = User::factory()->create([
            'role' => 'driver',
            'company_id' => $this->company->id,
            'api_token' => 'driver-token',
            'start_date' => '2026-11-30', // a Monday
            'payment_time' => '18:00:00',
        ]);
        $this->vehicle = Vehicle::create([
            'name' => 'Toyota',
            'license_plate' => 'ABC-2020',
            'company_id' => $this->company->id,
            'driver_id' => $this->driver->id,
            'driver_payment_amount' => 1000,
        ]);
    }

    private function setFrequency(string $frequency): void
    {
        Vehicle::whereKey($this->vehicle->id)->update(['payment_frequency' => $frequency]);
    }

    private function unpaidDates(): array
    {
        return collect($this->withToken('company-token')->getJson('/api/payments')->assertOk()->json())
            ->where('status', 'past_due')->pluck('payment_date')->sort()->values()->all();
    }

    private function pay(string $date)
    {
        return $this->withToken('driver-token')->postJson('/api/payments', ['payment_date' => $date, 'amount' => 1000]);
    }

    private function saveVehicle(array $data)
    {
        return $this->withToken('company-token')->putJson("/api/vehicles/{$this->vehicle->id}", $data);
    }

    public function test_daily_lists_every_unpaid_day_once_the_due_time_passes(): void
    {
        $this->pay('2026-12-02')->assertCreated();
        $expected = ['2026-11-30', '2026-12-01', '2026-12-03', '2026-12-04', '2026-12-05',
            '2026-12-06', '2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10'];
        $this->assertSame($expected, $this->unpaidDates());

        Carbon::setTestNow('2026-12-10 17:00:00');
        $this->assertSame(array_slice($expected, 0, -1), $this->unpaidDates());

        $this->driver->update(['start_date' => null]);
        $this->assertSame([], $this->unpaidDates());
    }

    public function test_weekly_and_monthly_list_only_due_dates(): void
    {
        $this->setFrequency('weekly');
        $this->assertSame(['2026-12-07'], $this->unpaidDates());

        $this->setFrequency('monthly');
        $this->assertSame([], $this->unpaidDates());

        Carbon::setTestNow('2027-03-01 12:00:00');
        $this->driver->update(['start_date' => '2026-12-31']);
        $this->assertSame(['2027-01-31', '2027-02-28'], $this->unpaidDates());
    }

    public function test_changing_the_type_keeps_old_unpaid_days_and_their_amount(): void
    {
        $this->pay('2026-12-02')->assertCreated();
        $before = $this->unpaidDates();

        $this->saveVehicle(['payment_frequency' => 'weekly', 'driver_payment_amount' => 7000])->assertOk();

        $this->assertSame('weekly', $this->vehicle->fresh()->payment_frequency);
        $this->assertSame($before, $this->unpaidDates());
        $this->assertSame(0, Payment::where('status', 'past_due')->where('amount', '!=', 1000)->count());

        $count = Payment::count();
        $this->saveVehicle(['payment_frequency' => 'weekly', 'name' => 'Toyota 2'])->assertOk();
        $this->saveVehicle(['name' => 'Toyota 3'])->assertOk();
        $this->assertSame($count, Payment::count());

        // An old unpaid day can still be paid on its own.
        $this->pay('2026-12-03')->assertCreated()->assertJsonPath('payment_date', '2026-12-03');
        $this->assertSame($count, Payment::count());
    }

    public function test_unknown_type_is_rejected(): void
    {
        $this->saveVehicle(['payment_frequency' => 'yearly'])->assertUnprocessable();
    }

    public function test_weekly_driver_pays_once_per_week(): void
    {
        $this->setFrequency('weekly');

        $this->pay('2026-12-10')->assertCreated()->assertJsonPath('payment_date', '2026-12-14');
        $this->pay('2026-12-11')->assertCreated();
        $this->assertSame(1, Payment::count());
        $this->withToken('driver-token')->getJson('/api/payments/today-status')->assertJsonPath('has_paid_today', true);

        Payment::query()->update(['status' => 'approved']);
        $this->pay('2026-12-12')->assertUnprocessable();
        $this->assertSame('approved', Payment::first()->status);

        $this->pay('2026-12-15')->assertCreated()->assertJsonPath('payment_date', '2026-12-21');
    }

    public function test_marked_unpaid_is_not_reported_as_paid(): void
    {
        $this->pay('2026-12-10')->assertCreated();
        Payment::query()->update(['status' => 'past_due']);
        $this->withToken('driver-token')->getJson('/api/payments/today-status')->assertJsonPath('has_paid_today', false);
    }

    public function test_reminders_are_sent_only_on_due_dates(): void
    {
        $this->artisan('app:check-missed-payments');
        $this->assertSame(1, Notification::where('user_id', $this->driver->id)->count());

        Notification::query()->delete();
        $this->setFrequency('weekly');
        $this->artisan('app:check-missed-payments');
        $this->assertSame(0, Notification::count());

        Carbon::setTestNow('2026-12-14 18:30:00');
        $this->artisan('app:check-missed-payments');
        $this->assertSame(1, Notification::where('user_id', $this->driver->id)->count());
    }

    public function test_login_tokens_are_not_sent_with_payments(): void
    {
        $this->pay('2026-12-10')->assertCreated();
        $body = $this->withToken('driver-token')->getJson('/api/payments')->assertOk()->getContent();
        $this->assertStringNotContainsString('company-token', $body);
    }

    private function payDays(array $dates, bool $withSlip = true)
    {
        Storage::fake('public');
        $slip = $withSlip ? ['slip' => UploadedFile::fake()->create('slip.pdf', 10, 'application/pdf')] : [];

        return $this->withToken('driver-token')->withHeader('Accept', 'application/json')
            ->post('/api/payments', ['payment_dates' => $dates, 'amount' => '1000'] + $slip);
    }

    public function test_daily_driver_pays_several_days_at_once_and_one_tap_approves_them(): void
    {
        $days = ['2026-12-09', '2026-12-10', '2026-12-12']; // missed, today, future
        Log::spy(); // the push service logs once per notification it is asked to send
        $this->payDays([...$days, '2026-12-12'])->assertCreated();

        $payments = Payment::orderBy('payment_date')->get();
        $this->assertSame($days, $payments->pluck('payment_date')->all());
        $this->assertSame(['pending'], $payments->pluck('status')->unique()->all());
        $this->assertCount(1, $payments->pluck('slip_path')->unique());
        $this->assertEquals(3000, $payments->sum('amount'));
        $this->assertNotContains('2026-12-09', $this->unpaidDates());

        $this->withToken('company-token')
            ->putJson("/api/payments/{$payments[0]->id}/approve", ['ids' => $payments->pluck('id')->all()])
            ->assertOk()->assertJsonPath('status', 'approved');

        $this->assertSame(['approved'], Payment::pluck('status')->unique()->all());
        foreach ([$this->company, $this->driver] as $user) {
            Log::shouldHaveReceived('info')->with("FCM: User {$user->id} has no FCM token")->once();
        }
    }

    public function test_paying_several_days_is_refused_without_saving_anything(): void
    {
        $days = ['2026-12-08', '2026-12-09'];

        $this->payDays([])->assertStatus(422);
        $this->payDays(['2026-12-08', 'not a date'])->assertStatus(422);
        foreach (['weekly', 'monthly'] as $type) {
            $this->setFrequency($type);
            $this->payDays($days)->assertStatus(422);
        }
        $this->assertSame(0, Payment::count());

        $this->setFrequency('daily');
        $this->pay('2026-12-09')->assertCreated();
        Payment::query()->update(['status' => 'approved']);
        $this->payDays($days)->assertStatus(422);
        $this->assertSame(1, Payment::count());
    }

    public function test_days_paid_without_a_slip_share_one_save_time(): void
    {
        Payment::saved(fn () => Carbon::setTestNow(now()->addSecond()));

        $this->payDays(['2026-12-08', '2026-12-09', '2026-12-10'], withSlip: false)->assertCreated();

        // The app groups them into one card by this time.
        $this->assertSame(3, Payment::whereNull('slip_path')->where('status', 'pending')->count());
        $this->assertCount(1, Payment::pluck('updated_at')->unique());
    }

    public function test_approving_touches_only_the_days_asked_for_and_only_own_payments(): void
    {
        $this->payDays(['2026-12-08', '2026-12-09'])->assertCreated();
        [$first, $second] = Payment::orderBy('payment_date')->get()->all();

        $other = User::factory()->create(['role' => 'company']);
        $foreign = $second->replicate()->fill(['company_id' => $other->id]);
        $foreign->save();

        $approve = fn ($body) => $this->withToken('company-token')->putJson("/api/payments/{$first->id}/approve", $body);

        $approve([])->assertOk();
        $this->assertSame('pending', $second->fresh()->status);

        $approve(['ids' => [$second->id, $foreign->id]])->assertOk();
        $this->assertSame('approved', $second->fresh()->status);
        $this->assertSame('pending', $foreign->fresh()->status);
    }
}
