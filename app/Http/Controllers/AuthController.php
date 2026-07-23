<?php

namespace App\Http\Controllers;

use App\Services\QuadrangService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use RuntimeException;

class AuthController extends Controller
{
    public function __construct(protected QuadrangService $service) {}

    /**
     * @throws ConnectionException
     */
    public function login(): JsonResponse
    {
        try {
            $session = $this->service->login();
        } catch (RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 401);
        }

        return response()->json([
            'success' => true,
            'message' => 'Logged in successfully',
            'data' => [
                'csrf_token' => $session['csrf_token'],
                'session_id' => $session['session_id'],
            ],
        ]);
    }
}
