<?php

namespace App\Http\Controllers;

use App\Support\CustomerPackages;
use Illuminate\Http\{JsonResponse, Request};

final class CustomerPackageController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return $this->ok(CustomerPackages::index($request->user()))->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->ok(CustomerPackages::show($request->user(), $id))->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request): JsonResponse
    {
        return $this->ok(CustomerPackages::create($request->user(), $request->all()), 201)
            ->header('Cache-Control', 'private, no-store');
    }
}
