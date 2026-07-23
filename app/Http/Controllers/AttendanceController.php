<?php

namespace App\Http\Controllers;

use App\Services\QuadrangService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use RuntimeException;

class AttendanceController extends Controller
{
    public function __construct(protected QuadrangService $service) {}

    /**
     * @throws ConnectionException
     */
    public function clockIn(): JsonResponse
    {
        return $this->clock(fn () => $this->service->clockIn(), 'Clocked in', 'Already clocked in');
    }

    /**
     * @throws ConnectionException
     */
    public function clockOut(): JsonResponse
    {
        return $this->clock(fn () => $this->service->clockOut(), 'Clocked out', 'Already clocked out');
    }

    /**
     * @throws ConnectionException
     */
    public function status(): JsonResponse
    {
        $state = $this->service->attendanceState();

        if ($state === null) {
            return response()->json([
                'success' => false,
                'message' => 'Unable to read the attendance state from Quadrang',
            ], 502);
        }

        return response()->json([
            'success' => true,
            'data' => ['state' => $state],
        ]);
    }

    /**
     * @throws ConnectionException
     */
    protected function clock(callable $action, string $message, string $unchanged): JsonResponse
    {
        try {
            $result = $action();
        } catch (RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => $result['changed'] ? $message : $unchanged,
            'data' => $result,
        ]);
    }
}
