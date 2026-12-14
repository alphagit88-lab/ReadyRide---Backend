<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\FcmNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PaymentController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();

        $query = Payment::with(['vehicle', 'driver', 'company']);

        if ($user->role === 'driver') {
            // Driver sees all payments for their assigned vehicle (own)
            $vehicle = Vehicle::where('driver_id', $user->id)->first();
            if ($vehicle) {
                $query->where('vehicle_id', $vehicle->id)->where('driver_id', $user->id);
            } else {
                return response()->json([]);
            }
        } elseif ($user->role === 'company') {
            $query->where('company_id', $user->id);

            if ($request->filled('vehicle_id')) {
                $query->where('vehicle_id', $request->vehicle_id);
            }
            if ($request->filled('driver_id')) {
                $query->where('driver_id', $request->driver_id);
            }
        } else {
            return response()->json(['message' => 'Unauthorized role'], 403);
        }

        $actualPayments = $query->get();
        $allPayments = collect($actualPayments);

        if ($user->role === 'company') {
            $vehiclesQuery = Vehicle::where('company_id', $user->id)->whereNotNull('driver_id');
            if ($request->filled('vehicle_id')) {
                $vehiclesQuery->where('id', $request->vehicle_id);
            }
            $vehicles = $vehiclesQuery->get();

            $driverIds = $vehicles->pluck('driver_id')->toArray();
            if ($request->filled('driver_id')) {
                $driverIds = array_intersect($driverIds, [$request->driver_id]);
            }

            $drivers = User::whereIn('id', $driverIds)->whereNotNull('start_date')->get();

            foreach ($drivers as $driver) {
                $vehicle = $vehicles->where('driver_id', $driver->id)->first();
                if (!$vehicle)
                    continue;

                foreach ($vehicle->unpaidDates($driver) as $dateString) {
                    $allPayments->push((object) [
                        'id' => 'past_due_' . $driver->id . '_' . $dateString,
                        'vehicle_id' => $vehicle->id,
                        'driver_id' => $driver->id,
                        'company_id' => $user->id,
                        'payment_date' => $dateString,
                        'amount' => $vehicle->driver_payment_amount,
                        'status' => 'past_due',
                        'created_at' => $dateString . ' 00:00:00',
                        'vehicle' => $vehicle,
                        'driver' => $driver,
                        'company' => $user,
                    ]);
                }
            }
        }

        $sortedPayments = $allPayments->sortByDesc(function ($payment) {
            return is_array($payment)
                ? $payment['payment_date'] . '_' . $payment['created_at']
                : $payment->payment_date . '_' . $payment->created_at;
        })->values();

        return response()->json($sortedPayments);
    }

    public function store(Request $request)
    {
        $user = $request->user();

        if ($user->role !== 'driver') {
            return response()->json(['message' => 'Only drivers can make payments.'], 403);
        }

        $request->validate([
            'payment_date' => 'required_without:payment_dates|date',
            'payment_dates' => 'array|max:60',
            'payment_dates.*' => 'required|date',
            'amount' => 'required|numeric', // for each day
            'slip' => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:5120',
        ]);

        $vehicle = Vehicle::where('driver_id', $user->id)->first();
        if (!$vehicle) {
            return response()->json(['message' => 'You are not assigned to any vehicle.'], 400);
        }

        $payer = ['vehicle_id' => $vehicle->id, 'driver_id' => $user->id];
        $dates = collect($request->payment_dates ?: [$request->payment_date])
            ->map(fn($date) => \Carbon\Carbon::parse($date)->toDateString())
            ->unique();

        if ($dates->count() > 1 && in_array($vehicle->payment_frequency, ['weekly', 'monthly'])) {
            return response()->json(['message' => 'Only daily payments can be paid for many days at once.'], 422);
        }

        $payments = $dates->map(function ($date) use ($payer, $vehicle, $user) {
            // A date that already has its own payment keeps it; any other counts towards the next due date.
            if (!Payment::where($payer)->where('payment_date', $date)->exists()) {
                $date = $vehicle->dueDateFor($date, $user->start_date);
            }

            return Payment::firstOrNew($payer + ['payment_date' => $date]);
        });

        if ($approved = $payments->firstWhere('status', 'approved')) {
            return response()->json(['message' => "The payment for {$approved->payment_date} is already approved."], 422);
        }

        $slipPath = null;
        if ($request->hasFile('slip')) {
            $slipPath = $request->file('slip')->store('slips', 'public');
        }

        $now = now();
        DB::transaction(function () use ($payments, $user, $request, $slipPath, $now) {
            foreach ($payments as $payment) {
                $payment->company_id = $user->company_id;
                $payment->amount = $request->amount;
                if ($slipPath) {
                    $payment->slip_path = $slipPath;
                }
                $payment->status = 'pending';
                $payment->updated_at = $now; // the app groups days paid for together by this time
                $payment->save();
            }
        });

        $payment = $payments->first();

        // Send FCM notification to company
        if ($user->company_id) {
            $company = User::find($user->company_id);
            if ($company) {
                $total = number_format($payments->sum('amount'), 2);
                $days = $payments->count() > 1 ? " ({$payments->count()} days)" : '';
                $fcm = new FcmNotificationService();
                $fcm->sendToUser(
                    $company,
                    'New Payment Submitted',
                    "{$user->name} submitted a payment of Rs. {$total}{$days} for {$vehicle->license_plate}",
                    [
                        'type' => 'payment_submitted',
                        'payment_id' => (string) $payment->id,
                        'vehicle_id' => (string) $vehicle->id,
                    ]
                );
            }
        }

        return response()->json($payment->load(['vehicle', 'driver']), 201);
    }

    public function approve(Request $request, $id)
    {
        $user = $request->user();

        if ($user->role !== 'company') {
            return response()->json(['message' => 'Only companies can approve payments.'], 403);
        }

        $request->validate([
            'ids' => 'array',
            'ids.*' => 'integer',
        ]);

        $payment = Payment::where('company_id', $user->id)->with('driver')->findOrFail($id);

        // "ids" are the other days paid for together with this one.
        $payments = Payment::where('company_id', $user->id)
            ->where('driver_id', $payment->driver_id)
            ->where('status', 'pending')
            ->whereIn('id', $request->input('ids', []))
            ->where('id', '!=', $payment->id)
            ->get()
            ->prepend($payment);

        DB::transaction(fn() => $payments->each->update(['status' => 'approved']));

        // Send FCM notification to driver
        if ($payment->driver) {
            $total = number_format($payments->sum('amount'), 2);
            $paidFor = $payments->count() > 1 ? "{$payments->count()} days" : $payment->payment_date;
            $fcm = new FcmNotificationService();
            $fcm->sendToUser(
                $payment->driver,
                'Payment Approved ✓',
                "Your payment of Rs. {$total} for {$paidFor} has been approved!",
                [
                    'type' => 'payment_approved',
                    'payment_id' => (string) $payment->id,
                ]
            );
        }

        return response()->json($payment);
    }

    public function todayStatus(Request $request)
    {
        $user = $request->user();

        if ($user->role !== 'driver') {
            return response()->json(['message' => 'Only drivers.'], 403);
        }

        $vehicle = Vehicle::where('driver_id', $user->id)->first();
        if (!$vehicle) {
            return response()->json(['is_assigned' => false]);
        }

        $date = $vehicle->dueDateFor($request->query('date', now()->toDateString()), $user->start_date);

        $payment = Payment::where('driver_id', $user->id)
            ->where('vehicle_id', $vehicle->id)
            ->whereDate('payment_date', $date)
            ->first();

        return response()->json([
            'is_assigned' => true,
            'vehicle' => $vehicle,
            'has_paid_today' => $payment && $payment->status !== 'past_due',
            'payment' => $payment,
            'amount_due' => $vehicle->driver_payment_amount,
        ]);
    }

    public function toggleStatus(Request $request)
    {
        $user = $request->user();

        if ($user->role !== 'company') {
            return response()->json(['message' => 'Only companies can toggle payment statuses.'], 403);
        }

        $request->validate([
            'payment_id' => 'nullable|int',
            'driver_id' => 'required|exists:users,id',
            'payment_date' => 'required|date',
            'status' => 'required|in:approved,past_due',
        ]);

        $vehicle = Vehicle::where('driver_id', $request->driver_id)
            ->where('company_id', $user->id)
            ->first();

        if (!$vehicle) {
            return response()->json(['message' => 'Vehicle not found or unauthorized.'], 403);
        }

        // If a real DB payment ID is provided (not a generated past_due string)
        if ($request->filled('payment_id') && strpos($request->payment_id, 'past_due_') === false) {
            $payment = Payment::where('company_id', $user->id)
                ->where('id', $request->payment_id)
                ->first();

            if ($payment) {
                $payment->status = $request->status;
                $payment->save();
            } else {
                return response()->json(['message' => 'Payment not found.'], 404);
            }
        } else {
            // Create a new record (e.g., marking a fake past_due card as Paid)
            $payment = Payment::create([
                'vehicle_id' => $vehicle->id,
                'driver_id' => $request->driver_id,
                'company_id' => $user->id,
                'payment_date' => $request->payment_date,
                'amount' => $vehicle->driver_payment_amount,
                'status' => $request->status,
            ]);
        }

        return response()->json($payment->load(['vehicle', 'driver', 'company']));
    }
}