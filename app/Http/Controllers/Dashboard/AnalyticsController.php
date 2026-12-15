<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\Doctor;
use App\Models\Reservation;
use App\Models\Complex;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class AnalyticsController extends Controller
{
    public function index(Request $request)
    {
        $startDate = $request->get('start_date', Carbon::now('Africa/Khartoum')->startOfMonth()->toDateString());
        $endDate = $request->get('end_date', Carbon::now('Africa/Khartoum')->toDateString());

        return response()->json([
            'overview' => $this->getOverview($startDate, $endDate),
            'reservations' => $this->getReservationsStats($startDate, $endDate),
            'doctors' => $this->getDoctorsStats($startDate, $endDate),
            'complexes' => $this->getComplexesStats($startDate, $endDate),
            'majors' => $this->getMajorsStats($startDate, $endDate),
            'patients' => $this->getPatientsStats($startDate, $endDate),
            'previous' => $this->getPreviousPeriod($startDate, $endDate),
            'trend' => $this->getMonthlyTrend(),
            'period_counts' => $this->getReservationPeriodCounts(),
        ]);
    }

    /**
     * Reservation counts by period (for dashboard widget). Allowed for analytics.view or reservations.manage.
     */
    public function periodCounts(Request $request)
    {
        return response()->json([
            'period_counts' => $this->getReservationPeriodCounts(),
        ]);
    }

    /**
     * Reservation counts for fixed periods: today, this week, next week, current month, next month, total.
     */
    protected function getReservationPeriodCounts(): array
    {
        $tz = 'Africa/Khartoum';
        $now = Carbon::now($tz);

        $todayStart = $now->copy()->startOfDay()->toDateString();
        $todayEnd = $now->copy()->endOfDay()->toDateString();

        $thisWeekStart = $now->copy()->startOfWeek(Carbon::MONDAY)->toDateString();
        $thisWeekEnd = $now->copy()->endOfWeek(Carbon::SUNDAY)->toDateString();

        $nextWeekStart = $now->copy()->addWeek()->startOfWeek(Carbon::MONDAY)->toDateString();
        $nextWeekEnd = $now->copy()->addWeek()->endOfWeek(Carbon::SUNDAY)->toDateString();

        $currentMonthStart = $now->copy()->startOfMonth()->toDateString();
        $currentMonthEnd = $now->copy()->endOfMonth()->toDateString();

        $nextMonthStart = $now->copy()->addMonth()->startOfMonth()->toDateString();
        $nextMonthEnd = $now->copy()->addMonth()->endOfMonth()->toDateString();

        return [
            'today' => Reservation::whereBetween('date', [$todayStart, $todayEnd])->count(),
            'this_week' => Reservation::whereBetween('date', [$thisWeekStart, $thisWeekEnd])->count(),
            'next_week' => Reservation::whereBetween('date', [$nextWeekStart, $nextWeekEnd])->count(),
            'current_month' => Reservation::whereBetween('date', [$currentMonthStart, $currentMonthEnd])->count(),
            'next_month' => Reservation::whereBetween('date', [$nextMonthStart, $nextMonthEnd])->count(),
            'total' => Reservation::count(),
        ];
    }

    protected function getOverview($startDate, $endDate)
    {
        return [
            'total_doctors' => Doctor::count(),
            'active_doctors' => Doctor::where('status', 'active')->count(),
            'total_complexes' => Complex::count(),
            'total_reservations' => Reservation::whereBetween('date', [$startDate, $endDate])->count(),
            'confirmed_reservations' => Reservation::whereBetween('date', [$startDate, $endDate])
                ->where('status', 'confirmed')->count(),
            'pending_reservations' => Reservation::whereBetween('date', [$startDate, $endDate])
                ->where('status', 'pending')->count(),
            'cancelled_reservations' => Reservation::whereBetween('date', [$startDate, $endDate])
                ->where('status', 'cancelled')->count(),
        ];
    }

    protected function getReservationsStats($startDate, $endDate)
    {
        // Daily reservations
        $daily = Reservation::whereBetween('date', [$startDate, $endDate])
            ->selectRaw('DATE(date) as day, COUNT(*) as count')
            ->groupBy('day')
            ->orderBy('day')
            ->get();

        // Weekly reservations
        $weekly = Reservation::whereBetween('date', [$startDate, $endDate])
            ->selectRaw('YEARWEEK(date, 1) as week, COUNT(*) as count')
            ->groupBy('week')
            ->orderBy('week')
            ->get();

        // Monthly reservations
        $monthly = Reservation::whereBetween('date', [$startDate, $endDate])
            ->selectRaw('DATE_FORMAT(date, "%Y-%m") as month, COUNT(*) as count')
            ->groupBy('month')
            ->orderBy('month')
            ->get();

        // By status
        $byStatus = Reservation::whereBetween('date', [$startDate, $endDate])
            ->selectRaw('status, COUNT(*) as count')
            ->groupBy('status')
            ->get();

        $dailyByStatus = Reservation::whereBetween('date', [$startDate, $endDate])
            ->selectRaw('DATE(date) as day, status, COUNT(*) as count')
            ->groupBy('day', 'status')
            ->orderBy('day')
            ->get();

        // Ticket bookings have no time. WEEKDAY() is 0 for Monday.
        $byHour = Reservation::whereBetween('date', [$startDate, $endDate])
            ->whereNotNull('time')
            ->selectRaw('WEEKDAY(date) as weekday, HOUR(time) as hour, COUNT(*) as count')
            ->groupBy('weekday', 'hour')
            ->toBase()
            ->get();

        // Only bookings made by an admin carry a source.
        $bySource = Reservation::whereBetween('date', [$startDate, $endDate])
            ->selectRaw("COALESCE(created_source, 'app') as source, COUNT(*) as count")
            ->groupBy('source')
            ->toBase()
            ->get();

        return [
            'daily' => $daily,
            'weekly' => $weekly,
            'monthly' => $monthly,
            'by_status' => $byStatus,
            'daily_by_status' => $dailyByStatus,
            'by_hour' => $byHour,
            'by_source' => $bySource,
        ];
    }

    protected function getDoctorsStats($startDate, $endDate)
    {
        // Top doctors by reservations
        $topDoctors = Reservation::whereBetween('date', [$startDate, $endDate])
            ->selectRaw("doctor_id, COUNT(*) as reservations_count, CAST(SUM(status = 'cancelled') AS UNSIGNED) as cancelled_count, CAST(SUM(status = 'no_show') AS UNSIGNED) as no_show_count")
            ->with('doctor')
            ->groupBy('doctor_id')
            ->orderBy('reservations_count', 'desc')
            ->limit(10)
            ->get();
        $this->addPreviousCounts($topDoctors, 'doctor_id', $startDate, $endDate);

        // Doctors by status
        $byStatus = Doctor::selectRaw('status, COUNT(*) as count')
            ->groupBy('status')
            ->get();

        return [
            'top_doctors' => $topDoctors,
            'by_status' => $byStatus,
        ];
    }

    protected function getComplexesStats($startDate, $endDate)
    {
        // Top complexes by reservations
        $topComplexes = Reservation::whereBetween('date', [$startDate, $endDate])
            ->selectRaw('complex_id, COUNT(*) as reservations_count')
            ->with('complex')
            ->groupBy('complex_id')
            ->orderBy('reservations_count', 'desc')
            ->limit(10)
            ->get();
        $this->addPreviousCounts($topComplexes, 'complex_id', $startDate, $endDate);

        return [
            'top_complexes' => $topComplexes,
        ];
    }

    /** A doctor with several majors counts once under each of them. */
    protected function getMajorsStats($startDate, $endDate)
    {
        return Reservation::whereBetween('date', [$startDate, $endDate])
            ->join('doctor_major', 'doctor_major.doctor_id', '=', 'reservations.doctor_id')
            ->join('majors', 'majors.id', '=', 'doctor_major.major_id')
            ->selectRaw('majors.id as major_id, majors.name as name, COUNT(*) as count')
            ->groupBy('majors.id', 'majors.name')
            ->orderByDesc('count')
            ->limit(10)
            ->toBase()
            ->get();
    }

    /** Patients are told apart by phone, because one account can book for several people. */
    protected function getPatientsStats($startDate, $endDate): array
    {
        $firstVisits = Reservation::where('date', '<=', $endDate)
            ->selectRaw('patient_phone, MIN(date) as first_date, MAX(date) as last_date')
            ->groupBy('patient_phone')
            ->toBase();

        $counts = DB::query()->fromSub($firstVisits, 'visits')
            ->where('last_date', '>=', $startDate)
            ->selectRaw('COUNT(*) as total, COALESCE(SUM(first_date >= ?), 0) as new_count', [$startDate])
            ->first();

        return [
            'new' => (int) $counts->new_count,
            'returning' => (int) $counts->total - (int) $counts->new_count,
        ];
    }

    /** The period of the same length right before the chosen one. */
    protected function previousRange($startDate, $endDate): array
    {
        $start = Carbon::parse($startDate);
        $days = (int) $start->diffInDays(Carbon::parse($endDate)) + 1;

        return [$start->copy()->subDays($days)->toDateString(), $start->copy()->subDay()->toDateString()];
    }

    protected function getPreviousPeriod($startDate, $endDate): array
    {
        [$from, $to] = $this->previousRange($startDate, $endDate);

        return [
            'start_date' => $from,
            'end_date' => $to,
            'daily' => Reservation::whereBetween('date', [$from, $to])
                ->selectRaw('DATE(date) as day, COUNT(*) as count')
                ->groupBy('day')
                ->orderBy('day')
                ->get(),
            'by_status' => Reservation::whereBetween('date', [$from, $to])
                ->selectRaw('status, COUNT(*) as count')
                ->groupBy('status')
                ->get(),
            'patients' => $this->getPatientsStats($from, $to),
        ];
    }

    protected function addPreviousCounts($rows, string $column, $startDate, $endDate): void
    {
        $counts = Reservation::whereBetween('date', $this->previousRange($startDate, $endDate))
            ->whereIn($column, $rows->pluck($column))
            ->selectRaw("{$column}, COUNT(*) as count")
            ->groupBy($column)
            ->pluck('count', $column);

        $rows->each(fn ($row) => $row->setAttribute('previous_count', (int) ($counts[$row->{$column}] ?? 0)));
    }

    /** This month and the 11 before it, whatever period is chosen. */
    protected function getMonthlyTrend()
    {
        $now = Carbon::now('Africa/Khartoum');

        return Reservation::whereBetween('date', [
            $now->copy()->startOfMonth()->subMonths(11)->toDateString(),
            $now->copy()->endOfMonth()->toDateString(),
        ])
            ->selectRaw("DATE_FORMAT(date, '%Y-%m') as month, COUNT(*) as count, CAST(SUM(status = 'cancelled') AS UNSIGNED) as cancelled")
            ->groupBy('month')
            ->orderBy('month')
            ->toBase()
            ->get();
    }
}
