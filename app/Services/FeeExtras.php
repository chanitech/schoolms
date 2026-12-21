<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\Student;
use App\Models\StudentBill;
use Illuminate\Support\Facades\DB;

/**
 * School bus and school shop bills that parents of continuing students choose
 * on the school website: one of each per student per year, with the route or
 * the items in `details`. The website works out the prices from its own price
 * lists. A parent can change or remove one until money is put on it; after
 * that only the school changes it (Finance → Student Bills).
 */
class FeeExtras
{
    /** Order in which payments fill a student's bills of one due date. */
    public const RANK = [null => 0, 'bus' => 1, 'shop' => 2];

    public const CATEGORIES = ['bus', 'shop'];

    public static function current(Student $student, string $category, int $year): ?StudentBill
    {
        return StudentBill::withoutGlobalScope('school')
            ->where('student_id', $student->id)
            ->where('category', $category)
            ->get()
            ->first(fn (StudentBill $b) => (int) ($b->details['year'] ?? 0) === $year);
    }

    public static function locked(StudentBill $bill): bool
    {
        return round((float) $bill->amount_paid, 2) != 0.0
            || Payment::withoutGlobalScope('school')->where('student_bill_id', $bill->id)->exists();
    }

    /**
     * @param  array{route:string, route_name:string, plan:string, plan_label:string, trips:int, amount:int, pickup?:?string}|null  $bus
     * @return array{title:string, amount:float, details:array}|null
     */
    public static function busBill(int $year, ?array $bus): ?array
    {
        if (! $bus) return null;

        return [
            'title' => "School bus {$year}: {$bus['route_name']}, {$bus['plan_label']} ({$bus['trips']} ".((int) $bus['trips'] === 1 ? 'trip' : 'trips').')',
            'amount' => (float) $bus['amount'],
            'details' => [
                'year' => $year,
                'route' => $bus['route'],
                'route_name' => $bus['route_name'],
                'plan' => $bus['plan'],
                'plan_label' => $bus['plan_label'],
                'trips' => (int) $bus['trips'],
                'pickup' => $bus['pickup'] ?? null,
                'source' => FeeAccount::SOURCE_WEBSITE,
            ],
        ];
    }

    /**
     * @param  list<array{code:string, name:string, price:int, quantity:int}>|null  $items
     * @return array{title:string, amount:float, details:array}|null
     */
    public static function shopBill(int $year, ?array $items): ?array
    {
        $items = collect($items ?? [])
            ->filter(fn ($i) => (int) $i['quantity'] > 0)
            ->map(fn ($i) => [
                'code' => $i['code'],
                'name' => $i['name'],
                'price' => (int) $i['price'],
                'quantity' => (int) $i['quantity'],
                'subtotal' => (int) $i['price'] * (int) $i['quantity'],
            ])
            ->values();
        if ($items->isEmpty()) return null;

        $count = $items->sum('quantity');

        return [
            'title' => "School shop {$year}: {$count} ".($count === 1 ? 'item' : 'items'),
            'amount' => (float) $items->sum('subtotal'),
            'details' => ['year' => $year, 'items' => $items->all(), 'source' => FeeAccount::SOURCE_WEBSITE],
        ];
    }

    /** Whether a bill already holds what was asked (same route and period, or the same items). */
    private static function same(StudentBill $bill, array $wanted): bool
    {
        $key = fn (array $d) => $bill->category === 'shop'
            ? collect($d['items'] ?? [])->mapWithKeys(fn ($i) => [$i['code'] => [(int) $i['quantity'], (int) $i['price']]])->sortKeys()->all()
            : [$d['route'] ?? null, $d['plan'] ?? null, $d['pickup'] ?? null];

        return round((float) $bill->total_amount, 2) === round($wanted['amount'], 2)
            && $key($bill->details ?? []) === $key($wanted['details']);
    }

    /**
     * Make the student's bus and shop bills for the year what the parent
     * chose (null: none). Nothing changes if a bill that would change already
     * has money on it.
     *
     * @param  array<string, array{title:string, amount:float, details:array}|null>  $wanted  'bus' and/or 'shop'
     * @return array{ok:bool, changes:array<string,string>, locked:list<string>}
     */
    public static function set(Student $student, int $year, array $wanted): array
    {
        return DB::transaction(function () use ($student, $year, $wanted) {
            $plan = [];
            $locked = [];
            foreach ($wanted as $category => $want) {
                $bill = self::current($student, $category, $year);
                $action = match (true) {
                    ! $bill && ! $want => 'unchanged',
                    ! $bill => 'created',
                    $want && self::same($bill, $want) => 'unchanged',
                    self::locked($bill) => 'locked',
                    ! $want => 'removed',
                    default => 'updated',
                };
                if ($action === 'locked') $locked[] = $category;
                $plan[$category] = [$action, $bill, $want];
            }
            if ($locked) {
                return ['ok' => false, 'changes' => [], 'locked' => $locked];
            }

            $changes = [];
            foreach ($plan as $category => [$action, $bill, $want]) {
                $changes[$category] = $action;
                if ($action === 'removed') {
                    $bill->delete();
                } elseif ($action === 'updated') {
                    $bill->forceFill(['notes' => $want['title'], 'details' => $want['details'], 'total_amount' => $want['amount']]);
                    FeeAccount::refresh($bill);
                } elseif ($action === 'created') {
                    StudentBill::withoutGlobalScope('school')->create([
                        'school_id' => $student->school_id,
                        'student_id' => $student->id,
                        'bill_id' => null,
                        'category' => $category,
                        'details' => $want['details'],
                        'total_amount' => $want['amount'],
                        'amount_paid' => 0,
                        'balance' => $want['amount'],
                        'status' => 'unpaid',
                        'notes' => $want['title'],
                    ]);
                }
            }

            return ['ok' => true, 'changes' => $changes, 'locked' => []];
        });
    }
}
