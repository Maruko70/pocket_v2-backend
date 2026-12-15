<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\Doctor;
use App\Models\DoctorUser;
use App\Rules\SudanPhoneNumber;
use App\Services\DoctorStatusService;
use App\Support\DoctorCache;
use App\Support\PublicStorageUrl;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class DoctorManagementController extends Controller
{
    protected $statusService;

    public function __construct(DoctorStatusService $statusService)
    {
        $this->statusService = $statusService;
    }

    public function index(Request $request)
    {
        $perPage = $request->get('per_page', 15);
        $page = $request->get('page', 1);
        $status = $request->get('status');
        $search = $request->get('search', $request->get('q'));
        $ids = $request->get('ids');
        $idList = $ids ? (is_array($ids) ? $ids : array_filter(array_map('intval', explode(',', $ids)))) : [];
        $hasSearch = $search && strlen(trim($search)) > 0;

        $query = Doctor::with(['complexes', 'majors']);

        if ($status) {
            $query->where('status', $status);
        }

        if ($hasSearch && !empty($idList)) {
            $term = trim($search);
            $query->where(function ($q) use ($term, $idList) {
                $q->where('name', 'like', "%{$term}%")
                    ->orWhereIn('id', $idList);
            });
        } elseif ($hasSearch) {
            $query->where('name', 'like', '%'.trim($search).'%');
        } elseif (!empty($idList)) {
            $query->whereIn('id', $idList);
        }

        if ($request->filled('complex_id')) {
            $complexId = $request->get('complex_id');
            $query->whereHas('complexes', fn ($q) => $q->where('complexes.id', $complexId));
        }

        if ($request->filled('major_id')) {
            $majorId = $request->get('major_id');
            $query->whereHas('majors', fn ($q) => $q->where('majors.id', $majorId));
        }

        $sortBy = in_array($request->get('sort_by'), ['name', 'status', 'created_at'], true)
            ? $request->get('sort_by')
            : 'id';
        $sortDir = $request->get('sort_dir') === 'desc' ? 'desc' : 'asc';
        $query->orderBy($sortBy, $sortDir);

        $doctors = $query->paginate($perPage, ['*'], 'page', $page);

        $items = collect($doctors->items())->map(function ($doctor) {
            $arr = $doctor->toArray();
            if (! empty($arr['image'])) {
                $arr['image'] = PublicStorageUrl::resolve($arr['image']);
            }

            return $arr;
        })->values()->all();

        return response()->json([
            'doctors' => $items,
            'pagination' => [
                'current_page' => $doctors->currentPage(),
                'per_page' => $doctors->perPage(),
                'total' => $doctors->total(),
                'last_page' => $doctors->lastPage(),
            ],
        ]);
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'bio' => 'nullable|string',
            'image' => 'nullable|file|mimes:jpeg,jpg,png,gif,webp|max:2048',
            'complex_ids' => 'nullable|array',
            'complex_ids.*' => 'exists:complexes,id',
            'major_ids' => 'nullable|array',
            'major_ids.*' => 'exists:majors,id',
            'account_phone' => ['nullable', 'string', new SudanPhoneNumber()],
            'account_password' => 'nullable|string|min:6|required_with:account_phone',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        // If phone provided without password or vice versa
        if ($request->filled('account_phone') xor $request->filled('account_password')) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => [
                    'account_phone' => ['Both phone and password are required to create a doctor account.'],
                ],
            ], 422);
        }

        // Check phone uniqueness before creating doctor (only if creating account)
        $normalizedPhone = null;
        if ($request->filled('account_phone')) {
            $normalizedPhone = SudanPhoneNumber::normalize($request->account_phone);
            if (DoctorUser::where('phone', $normalizedPhone)->exists()) {
                return response()->json([
                    'message' => 'Validation failed',
                    'errors' => ['account_phone' => ['This phone number is already used by another doctor account.']],
                ], 422);
            }
        }

        $doctor = DB::transaction(function () use ($request, $normalizedPhone) {
            $data = $request->only(['name', 'bio']);
            $data['status'] = 'active';

            if ($request->hasFile('image')) {
                $data['image'] = $request->file('image')->store('doctors', 'public');
            }

            $doctor = Doctor::create($data);

            if ($request->has('complex_ids')) {
                $doctor->complexes()->attach($request->input('complex_ids', []));
            }

            if ($request->has('major_ids')) {
                $doctor->majors()->attach($request->input('major_ids', []));
            }

            // Create doctor user (portal login) if phone and password provided
            if ($normalizedPhone && $request->filled('account_password')) {
                DoctorUser::create([
                    'doctor_id' => $doctor->id,
                    'phone' => $normalizedPhone,
                    'password' => $request->account_password,
                ]);
            }

            return $doctor;
        });

        DoctorCache::flush();

        $doctor->load(['complexes', 'majors', 'doctorUser']);
        $payload = $doctor->toArray();
        if (! empty($payload['image'])) {
            $payload['image'] = PublicStorageUrl::resolve($payload['image']);
        }

        return response()->json([
            'message' => 'Doctor created successfully',
            'doctor' => $payload,
        ], 201);
    }

    public function show($id)
    {
        $doctor = Doctor::with(['complexes', 'majors', 'statusHistory', 'doctorUser'])->findOrFail($id);

        $doctorArray = $doctor->toArray();
        if (! empty($doctorArray['image'])) {
            $doctorArray['image'] = PublicStorageUrl::resolve($doctorArray['image']);
        }
        if ($doctor->doctorUser) {
            $doctorArray['doctor_user'] = ['phone' => $doctor->doctorUser->phone];
        }

        return response()->json([
            'doctor' => $doctorArray,
        ]);
    }

    public function update(Request $request, $id)
    {
        $doctor = Doctor::with('doctorUser')->findOrFail($id);
        $hasPortalAccount = (bool) $doctor->doctorUser;

        $validator = Validator::make($request->all(), [
            'name' => 'sometimes|string|max:255',
            'bio' => 'nullable|string',
            'image' => 'nullable|file|mimes:jpeg,jpg,png,gif,webp|max:2048',
            'complex_ids' => 'nullable|array',
            'complex_ids.*' => 'exists:complexes,id',
            'major_ids' => 'nullable|array',
            'major_ids.*' => 'exists:majors,id',
            'account_phone' => ['nullable', 'string', new SudanPhoneNumber()],
            // Password required with phone only when creating a new portal account.
            'account_password' => [
                'nullable',
                'string',
                'min:6',
                $hasPortalAccount ? 'nullable' : 'required_with:account_phone',
            ],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $wantsAccountUpdate = $request->filled('account_phone') || $request->filled('account_password');

        // Creating a new portal account needs both phone and password.
        if ($wantsAccountUpdate && ! $hasPortalAccount) {
            if (! $request->filled('account_phone') || ! $request->filled('account_password')) {
                return response()->json([
                    'message' => 'Validation failed',
                    'errors' => [
                        'account_phone' => ['Both phone and password are required to create a doctor portal account.'],
                    ],
                ], 422);
            }
        }

        // Resolve phone for account changes before mutating the doctor.
        $normalizedPhone = null;
        if ($request->filled('account_phone')) {
            $normalizedPhone = SudanPhoneNumber::normalize($request->account_phone);
        } elseif ($request->filled('account_password') && $hasPortalAccount) {
            $normalizedPhone = $doctor->doctorUser->phone;
        }

        if ($normalizedPhone) {
            $existing = DoctorUser::where('phone', $normalizedPhone)
                ->where('doctor_id', '!=', $doctor->id)
                ->first();
            if ($existing) {
                return response()->json([
                    'message' => 'Validation failed',
                    'errors' => ['account_phone' => ['This phone number is already used by another doctor account.']],
                ], 422);
            }
        }

        $doctor = DB::transaction(function () use ($request, $doctor, $wantsAccountUpdate, $normalizedPhone) {
            $data = $request->only(['name', 'bio']);

            if ($request->hasFile('image')) {
                if ($doctor->image) {
                    Storage::disk('public')->delete($doctor->image);
                }
                $data['image'] = $request->file('image')->store('doctors', 'public');
            }

            if (! empty($data)) {
                $doctor->update($data);
            }

            if ($request->has('complex_ids')) {
                $doctor->complexes()->sync($request->input('complex_ids', []));
            }

            if ($request->has('major_ids')) {
                $doctor->majors()->sync($request->input('major_ids', []));
            }

            if ($wantsAccountUpdate && $normalizedPhone) {
                $accountData = ['phone' => $normalizedPhone];
                if ($request->filled('account_password')) {
                    $accountData['password'] = $request->account_password;
                }

                DoctorUser::updateOrCreate(
                    ['doctor_id' => $doctor->id],
                    $accountData
                );
            }

            return $doctor->fresh();
        });

        DoctorCache::flush();

        $doctor->load(['complexes', 'majors', 'doctorUser']);
        $payload = $doctor->toArray();
        if (! empty($payload['image'])) {
            $payload['image'] = PublicStorageUrl::resolve($payload['image']);
        }

        return response()->json([
            'message' => 'Doctor updated successfully',
            'doctor' => $payload,
        ]);
    }

    public function destroy($id)
    {
        $doctor = Doctor::findOrFail($id);

        if ($doctor->image) {
            Storage::disk('public')->delete($doctor->image);
        }

        $doctor->delete();

        DoctorCache::flush();

        return response()->json([
            'message' => 'Doctor deleted successfully',
        ]);
    }

    /**
     * Delete multiple doctors at once.
     */
    public function bulkDestroy(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'doctor_ids' => 'required|array|min:1|max:100',
            'doctor_ids.*' => 'integer|distinct|exists:doctors,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $doctorIds = $request->input('doctor_ids', []);
        $doctors = Doctor::whereIn('id', $doctorIds)->get();

        $deleted = DB::transaction(function () use ($doctors) {
            $count = 0;

            foreach ($doctors as $doctor) {
                if ($doctor->image) {
                    Storage::disk('public')->delete($doctor->image);
                }

                DoctorCache::flush();
                $doctor->delete();
                $count++;
            }

            return $count;
        });

        DoctorCache::flush();

        return response()->json([
            'message' => $deleted === 1
                ? '1 doctor deleted successfully'
                : "{$deleted} doctors deleted successfully",
            'count' => $deleted,
        ]);
    }

    public function updateStatus(Request $request, $id)
    {
        $doctor = Doctor::with(['complexes', 'majors', 'statusHistory'])->findOrFail($id);

        $validator = Validator::make($request->all(), [
            'status' => 'required|in:active,unavailable,suspended,disabled',
            'from_date' => 'required|date',
            'to_date' => 'nullable|date|after_or_equal:from_date',
            'is_auto_reactivate' => 'boolean',
            'start_mode' => 'nullable|in:immediate,start_of_day',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        [$fromDate, $toDate, $autoReactivate] = $this->resolveStatusWindow($request);

        $this->statusService->setDoctorStatus($doctor, $request->status, $fromDate, $toDate, $autoReactivate);

        return response()->json([
            'message' => 'Doctor status updated successfully',
            'doctor' => $doctor->fresh(),
        ]);
    }

    /**
     * Turn the requested range and start mode into the window to store.
     *
     * immediate:    starts now, even when the range begins later.
     * start_of_day: starts at 00:00 of the first day. Today's 00:00 has already
     *               passed, so a range beginning today starts at midnight tonight.
     *
     * @return array{0: \Carbon\Carbon, 1: ?\Carbon\Carbon, 2: bool}
     */
    private function resolveStatusWindow(Request $request): array
    {
        $today = \Carbon\Carbon::now(DoctorStatusService::TZ)->startOfDay();
        $from = \Carbon\Carbon::parse($request->from_date, DoctorStatusService::TZ)->startOfDay();
        $to = $request->to_date ? \Carbon\Carbon::parse($request->to_date, DoctorStatusService::TZ)->startOfDay() : null;

        if ($request->start_mode === 'immediate') {
            $from = $today->copy();
        } elseif ($request->start_mode === 'start_of_day' && $from->lte($today)) {
            $from = $today->copy()->addDay();
        }

        if ($to && $to->lt($from)) {
            throw ValidationException::withMessages([
                'to_date' => ['The last day must be on or after the day the status starts.'],
            ]);
        }

        return [$from, $to, $request->boolean('is_auto_reactivate', $to !== null)];
    }

    public function bulkUpdateStatus(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'doctor_ids' => 'required|array',
            'doctor_ids.*' => 'exists:doctors,id',
            'status' => 'required|in:active,unavailable,suspended,disabled',
            'from_date' => 'required|date',
            'to_date' => 'nullable|date|after_or_equal:from_date',
            'is_auto_reactivate' => 'boolean',
            'start_mode' => 'nullable|in:immediate,start_of_day',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $doctors = Doctor::whereIn('id', $request->doctor_ids)->get();
        [$fromDate, $toDate, $autoReactivate] = $this->resolveStatusWindow($request);

        $updated = [];

        foreach ($doctors as $doctor) {
            $this->statusService->setDoctorStatus($doctor, $request->status, $fromDate, $toDate, $autoReactivate);
            $updated[] = $doctor->fresh();
        }

        return response()->json([
            'message' => 'Doctor statuses updated successfully',
            'count' => count($updated),
            'doctors' => $updated,
        ]);
    }

    /**
     * Create or update doctor portal account (phone + password) for a doctor.
     */
    public function storeAccount(Request $request, $id)
    {
        $doctor = Doctor::findOrFail($id);

        $validator = Validator::make($request->all(), [
            'phone' => ['required', 'string', new SudanPhoneNumber()],
            'password' => 'required|string|min:6',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $normalizedPhone = SudanPhoneNumber::normalize($request->phone);

        // Ensure phone is not used by another doctor user
        $existing = DoctorUser::where('phone', $normalizedPhone)->where('doctor_id', '!=', $doctor->id)->first();
        if ($existing) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => ['phone' => ['This phone number is already used by another doctor account.']],
            ], 422);
        }

        $doctorUser = DoctorUser::updateOrCreate(
            ['doctor_id' => $doctor->id],
            [
                'phone' => $normalizedPhone,
                'password' => $request->password,
            ]
        );

        return response()->json([
            'message' => 'Doctor account saved successfully',
            'doctor_user' => [
                'id' => $doctorUser->id,
                'doctor_id' => $doctorUser->doctor_id,
                'phone' => $doctorUser->phone,
            ],
        ], $doctorUser->wasRecentlyCreated ? 201 : 200);
    }

    public function featured()
    {
        $doctors = Doctor::visible()
            ->featured()
            ->with(['complexes', 'majors'])
            ->get();

        return response()->json([
            'doctors' => $doctors,
            'doctor_ids' => $doctors->pluck('id')->values(),
        ]);
    }

    public function updateFeatured(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'doctor_ids' => 'present|array|max:6',
            'doctor_ids.*' => 'integer|distinct|exists:doctors,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $doctorIds = $request->input('doctor_ids', []);

        if ($doctorIds !== []) {
            // Active and unavailable doctors can be featured; suspended/disabled cannot.
            $visibleCount = Doctor::whereIn('id', $doctorIds)
                ->visible()
                ->count();

            if ($visibleCount !== count($doctorIds)) {
                return response()->json([
                    'message' => 'Validation failed',
                    'errors' => [
                        'doctor_ids' => ['Only active or unavailable doctors can be featured.'],
                    ],
                ], 422);
            }
        }

        DB::transaction(function () use ($doctorIds) {
            Doctor::query()->update(['featured_sort' => null]);

            foreach ($doctorIds as $index => $doctorId) {
                Doctor::where('id', $doctorId)->update([
                    'featured_sort' => $index + 1,
                ]);
            }
        });

        DoctorCache::flush();

        return response()->json([
            'message' => 'Featured doctors updated successfully',
            'doctor_ids' => $doctorIds,
        ]);
    }
}
