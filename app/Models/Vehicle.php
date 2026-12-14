<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Vehicle extends Model
{
    use HasFactory;

    protected $fillable = ['name', 'license_plate', 'status', 'driver_payment_amount', 'driver_id', 'company_id', 'vehicle_type', 'payment_frequency'];

    private function paysDaily(): bool
    {
        return !in_array($this->payment_frequency, ['weekly', 'monthly']);
    }

    /** Keep in step with isPaymentDue in the app's src/utils/paymentDue.ts. */
    public function isPaymentDue(string $date, ?string $startDate): bool
    {
        if ($this->paysDaily()) {
            return !$startDate || $date >= $startDate;
        }
        if (!$startDate || $date <= $startDate) {
            return false;
        }

        $day = Carbon::parse($date);
        $start = Carbon::parse($startDate);

        return $this->payment_frequency === 'weekly'
            ? $day->dayOfWeek === $start->dayOfWeek
            : $day->day === min($start->day, $day->daysInMonth);
    }

    /** The due date that a payment made on $date counts towards. */
    public function dueDateFor(string $date, ?string $startDate): string
    {
        if ($this->paysDaily() || !$startDate) {
            return $date;
        }

        $day = Carbon::parse(max($date, $startDate));
        while (!$this->isPaymentDue($day->toDateString(), $startDate)) {
            $day->addDay();
        }

        return $day->toDateString();
    }

    /** Due dates so far that this driver has no payment for. */
    public function unpaidDates(User $driver): array
    {
        if (!$driver->start_date) {
            return [];
        }

        $now = Carbon::now();
        $paid = Payment::where('vehicle_id', $this->id)->where('driver_id', $driver->id)->pluck('payment_date')->all();
        $unpaid = [];

        for ($day = Carbon::parse($driver->start_date); $day->lte($now); $day->addDay()) {
            $date = $day->toDateString();

            if ($date === $now->toDateString() && (!$driver->payment_time || $now->format('H:i:s') < $driver->payment_time)) {
                continue;
            }
            if ($this->isPaymentDue($date, $driver->start_date) && !in_array($date, $paid)) {
                $unpaid[] = $date;
            }
        }

        return $unpaid;
    }
}