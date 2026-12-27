<?php

namespace App\Http\Controllers;

use App\Support\PublishingPaymentCards;
use Illuminate\Http\{JsonResponse, Request};

final class PublishingPaymentCardController extends Controller
{
    private function result(array $data, int $status = 200): JsonResponse
    {
        return $this->ok($data, $status)->header('Cache-Control', 'private, no-store');
    }

    public function index(Request $request): JsonResponse
    {
        return $this->result(PublishingPaymentCards::list($request->user()));
    }

    public function options(Request $request): JsonResponse
    {
        return $this->result(PublishingPaymentCards::options($request->user()));
    }

    public function customers(Request $request): JsonResponse
    {
        return $this->result(PublishingPaymentCards::customers($request->user()));
    }

    public function show(Request $request, string $cardId): JsonResponse
    {
        return $this->result(PublishingPaymentCards::show($request->user(), $cardId));
    }

    public function history(Request $request): JsonResponse
    {
        return $this->result(PublishingPaymentCards::preview($request->user(), $request->query()));
    }

    public function opening(Request $request, string $cardId): JsonResponse
    {
        return $this->result(PublishingPaymentCards::setOpening($request->user(), $cardId, $request->all()));
    }

    public function exchange(Request $request, string $cardId): JsonResponse
    {
        return $this->result(PublishingPaymentCards::changeExchange($request->user(), $cardId, $request->all()));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->result(PublishingPaymentCards::create($request->user(), $request->all()), 201);
    }

    public function addEntry(Request $request, string $cardId): JsonResponse
    {
        return $this->result(PublishingPaymentCards::addEntry($request->user(), $cardId, $request->all()));
    }

    public function correct(Request $request, string $cardId): JsonResponse
    {
        return $this->result(PublishingPaymentCards::correct($request->user(), $cardId, $request->all()));
    }

    public function changeFee(Request $request, string $cardId): JsonResponse
    {
        return $this->result(PublishingPaymentCards::changeFee($request->user(), $cardId, $request->all()));
    }
}
