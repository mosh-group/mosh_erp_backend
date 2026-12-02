<?php

namespace App\Http\Controllers;

use App\Services\R29\FieldLocationSharing;
use Illuminate\Http\{JsonResponse, Request};

final class FieldLocationController extends Controller
{
    private const TOKEN = ['required', 'string', 'regex:/\A[A-Za-z0-9]{48}\z/'];

    public function eligibility(Request $request): JsonResponse
    {
        return $this->privateResponse(FieldLocationSharing::eligibility($request->user()));
    }

    public function start(Request $request): JsonResponse
    {
        return $this->privateResponse(FieldLocationSharing::start($request->user()));
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'shareToken' => self::TOKEN,
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'accuracy' => 'nullable|numeric|min:0',
        ]);

        return $this->privateResponse(FieldLocationSharing::update($request->user(), $data['shareToken'],
            (float) $data['latitude'], (float) $data['longitude'],
            isset($data['accuracy']) ? (float) $data['accuracy'] : null));
    }

    public function stop(Request $request): JsonResponse
    {
        $data = $request->validate(['shareToken' => self::TOKEN]);

        return $this->privateResponse(FieldLocationSharing::stop($request->user(), $data['shareToken']));
    }

    public function hrRows(Request $request): JsonResponse
    {
        return $this->privateResponse(FieldLocationSharing::hrRows($request->user()));
    }

    private function privateResponse(array $data): JsonResponse
    {
        return $this->ok($data)->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }
}

