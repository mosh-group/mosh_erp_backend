<?php

namespace App\Http\Controllers;

use App\Support\CustomerPackages;
use Illuminate\Http\{JsonResponse, Request};

final class CustomerPackageController extends Controller
{
    public function previewCustomerCorrection(Request $request): JsonResponse
    {
        return $this->ok(CustomerPackages::previewCustomerCorrection($request->user(), $request->query()))
            ->header('Cache-Control', 'private, no-store');
    }

    public function correctCustomer(Request $request): JsonResponse
    {
        return $this->ok(CustomerPackages::correctCustomer($request->user(), $request->all()))
            ->header('Cache-Control', 'private, no-store');
    }

    public function index(Request $request): JsonResponse
    {
        return $this->ok(CustomerPackages::index($request->user(), $request->boolean('archived')))->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->ok(CustomerPackages::show($request->user(), $id, $request->boolean('archived')))->header('Cache-Control', 'private, no-store');
    }

    public function finish(Request $request, string $id): JsonResponse
    {
        return $this->ok(CustomerPackages::finish($request->user(), $id, $request->all()))
            ->header('Cache-Control', 'private, no-store');
    }

    public function archive(Request $request, string $id): JsonResponse
    {
        return $this->ok(CustomerPackages::archive($request->user(), $id, $request->all()))
            ->header('Cache-Control', 'private, no-store');
    }

    public function requestReduction(Request $request, string $id): JsonResponse
    {
        return $this->ok(CustomerPackages::requestReduction($request->user(), $id, $request->all()))
            ->header('Cache-Control', 'private, no-store');
    }

    public function reviewReduction(Request $request, string $id, string $reductionId): JsonResponse
    {
        return $this->ok(CustomerPackages::reviewReduction($request->user(), $id, $reductionId, $request->all()))
            ->header('Cache-Control', 'private, no-store');
    }

    public function pricing(Request $request, string $id): JsonResponse
    {
        return $this->ok(CustomerPackages::pricing($request->user(), $id, $request->all()))
            ->header('Cache-Control', 'private, no-store');
    }

    public function invoiceDraft(Request $request, string $id): JsonResponse
    {
        return $this->ok(CustomerPackages::invoiceDraft($request->user(), $id, $request->all()))
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request): JsonResponse
    {
        return $this->ok(CustomerPackages::create($request->user(), $request->all()), 201)
            ->header('Cache-Control', 'private, no-store');
    }
}
