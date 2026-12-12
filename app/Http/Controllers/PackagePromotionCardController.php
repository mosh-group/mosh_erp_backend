<?php

namespace App\Http\Controllers;

use App\Support\PackagePromotionCards;
use Illuminate\Http\Request;

final class PackagePromotionCardController extends Controller
{
    public function index(Request $request)
    {
        return $this->ok(PackagePromotionCards::list($request->user()))->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request)
    {
        return $this->ok(PackagePromotionCards::create($request->user(), $request->all()), 201)
            ->header('Cache-Control', 'private, no-store');
    }

    public function addEntry(Request $request, string $cardId)
    {
        return $this->ok(PackagePromotionCards::addEntry($request->user(), $cardId, $request->all()), 201)
            ->header('Cache-Control', 'private, no-store');
    }

    public function settle(Request $request, string $cardId, string $entryId)
    {
        return $this->ok(PackagePromotionCards::settle($request->user(), $cardId, $entryId, $request->all()))
            ->header('Cache-Control', 'private, no-store');
    }
}
