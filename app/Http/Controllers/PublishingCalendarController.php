<?php

namespace App\Http\Controllers;

use App\Support\{ClientPromotionReport, DailyPublication, PromotionReport, PublishingCalendar, PublishingPeriodDeletion, PublishingPeriodDirectory, SponsoredCollections};
use Illuminate\Http\Request;

final class PublishingCalendarController extends Controller
{
    public function clients(Request $request)
    {
        return $this->ok(PublishingCalendar::clients($request->user()))->header('Cache-Control', 'private, no-store');
    }

    public function tables(Request $request)
    {
        return $this->ok(PublishingCalendar::tables($request->user()))->header('Cache-Control', 'private, no-store');
    }

    public function savedPeriods(Request $request)
    {
        return $this->ok(PublishingPeriodDirectory::list($request->user()))->header('Cache-Control', 'private, no-store');
    }

    public function deleteSavedPeriod(Request $request)
    {
        return $this->ok(PublishingPeriodDeletion::delete($request->user(), $request->all()))
            ->header('Cache-Control', 'private, no-store');
    }

    public function addClient(Request $request)
    {
        return $this->ok(PublishingCalendar::addClient($request->user(), $request->all()), 201)
            ->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, int $year, int $month, string $clientId)
    {
        return $this->ok(PublishingCalendar::show($request->user(), $year, $month, $clientId))
            ->header('Cache-Control', 'private, no-store');
    }

    public function save(Request $request, int $year, int $month, string $clientId)
    {
        return $this->ok(PublishingCalendar::save($request->user(), $year, $month, $clientId, $request->all()))
            ->header('Cache-Control', 'private, no-store');
    }

    public function showPromotionReport(Request $request, int $year, int $month)
    {
        return $this->ok(PromotionReport::show($request->user(), $year, $month))
            ->header('Cache-Control', 'private, no-store');
    }

    public function savePromotionReport(Request $request, int $year, int $month)
    {
        return $this->ok(PromotionReport::save($request->user(), $year, $month, $request->all()))
            ->header('Cache-Control', 'private, no-store');
    }

    public function showDailyPublication(Request $request, int $year, int $month)
    {
        return $this->ok(DailyPublication::show($request->user(), $year, $month))
            ->header('Cache-Control', 'private, no-store');
    }

    public function saveDailyPublication(Request $request, int $year, int $month)
    {
        return $this->ok(DailyPublication::save($request->user(), $year, $month, $request->all()))
            ->header('Cache-Control', 'private, no-store');
    }

    public function showClientPromotion(Request $request, int $year, int $month, string $clientId)
    {
        return $this->ok(ClientPromotionReport::show($request->user(), $year, $month, $clientId))
            ->header('Cache-Control', 'private, no-store');
    }

    public function saveClientPromotion(Request $request, int $year, int $month, string $clientId)
    {
        return $this->ok(ClientPromotionReport::save($request->user(), $year, $month, $clientId, $request->all()))
            ->header('Cache-Control', 'private, no-store');
    }

    public function showSponsoredCollections(Request $request, int $year)
    {
        return $this->ok(SponsoredCollections::show($request->user(), $year))
            ->header('Cache-Control', 'private, no-store');
    }

    public function saveSponsoredCollections(Request $request, int $year)
    {
        return $this->ok(SponsoredCollections::save($request->user(), $year, $request->all()))
            ->header('Cache-Control', 'private, no-store');
    }

    public function showSelaStoreCollections(Request $request, int $year)
    {
        return $this->ok(SponsoredCollections::show($request->user(), $year, selaStore: true))
            ->header('Cache-Control', 'private, no-store');
    }

    public function saveSelaStoreCollections(Request $request, int $year)
    {
        return $this->ok(SponsoredCollections::save($request->user(), $year, $request->all(), selaStore: true))
            ->header('Cache-Control', 'private, no-store');
    }
}
