<?php

namespace App\Http\Controllers;

use App\Services\QuadrangService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class TimeSheetController extends Controller
{
    public function __construct(protected QuadrangService $service) {}

    /**
     * @throws ConnectionException
     */
    public function create(Request $request): JsonResponse
    {
        $task = $request->has('task') ? $request->input('task') : 'Developing Cross Border Service Phase 2 dan Treasury MTM Report Phase 1';

        try {
            $created = $this->service->createTimeSheet();
        } catch (RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 401);
        }

        $response = $this->service->getCurrentTimeSheet();
        $timeSheetId = $this->service->findCurrentTimeSheetId($response->body());

        if ($timeSheetId === null) {
            return response()->json([
                'success' => false,
                'message' => 'Timesheet for the current month was not found',
                'error' => [
                    'created_timesheet' => $created,
                ],
            ], 404);
        }

        $result = $this->service->createTask($timeSheetId, $task);

        if ($result['failed'] > 0) {
            return response()->json([
                'success' => false,
                'message' => "Created {$result['created']} of ".($result['created'] + $result['failed']).' tasks',
                'data' => $result,
            ], 207);
        }

        return response()->json([
            'success' => true,
            'message' => "Created {$result['created']} tasks, skipped {$result['skipped']} already filled and {$result['holidays']} holidays",
            'data' => $result,
        ], 201);
    }
}
