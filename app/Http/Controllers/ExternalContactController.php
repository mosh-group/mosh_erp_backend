<?php

namespace App\Http\Controllers;

use App\Support\ExternalContactDirectory;
use Illuminate\Http\{JsonResponse, Request};

final class ExternalContactController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return $this->reply(ExternalContactDirectory::list($request->user()));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->reply(ExternalContactDirectory::save($request->user(), $request->all()), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return $this->reply(ExternalContactDirectory::save($request->user(), $request->all(), $id));
    }

    private function reply(array $data, int $status = 200): JsonResponse
    {
        return $this->ok($data, $status)->header('Cache-Control', 'private, no-store');
    }
}

