<?php

namespace App\Http\Controllers;

use App\Models\{Customer, Setting};
use App\Support\{DirectWorkBilling, R19Store};
use Illuminate\Http\Request;

final class DirectWorkReviewController extends Controller
{
    public function index(Request $request)
    {
        $inbox = Setting::readOnlySnapshot(fn () => DirectWorkBilling::inbox($request->user()));
        return $this->ok($inbox)->header('Cache-Control', 'private, no-store');
    }

    public function customers(Request $request)
    {
        // A reviewer can identify the client even outside Sales. Never return
        // the customer record, contacts, invoices or prices to this picker.
        abort_unless(DirectWorkBilling::count($request->user()) > 0, 403);
        $term = $request->validate(['q'=>'required|string|min:2|max:200'])['q'];
        $query = Customer::query();
        if (\App\Support\SalesCustomerAssignments::restricted($request->user())) {
            $query->whereKey(\App\Support\SalesCustomerAssignments::ids($request->user()));
        }
        $name = $query->getQuery()->getGrammar()->wrap('data->name');
        $literal = strtr(trim($term), ['!'=>'!!', '%'=>'!%', '_'=>'!_']);
        $customers = $query->whereRaw("lower($name) like ? escape '!'", ['%'.mb_strtolower($literal).'%'])
            ->whereNull('data->deletedAt')->whereNull('data->archivedAt')
            ->where(fn ($q) => $q->whereNull('data->active')->orWhere('data->active', true))
            ->orderBy('data->name')->orderBy('id')->limit(20)
            ->get(['id', 'data->name as name'])
            ->map(fn (Customer $c) => ['id'=>(string) $c->id, 'name'=>$c->name]);
        return $this->ok(['customers'=>$customers])->header('Cache-Control', 'private, no-store');
    }

    public function resolve(Request $request)
    {
        $actor = $request->user();
        $input = $request->validate([
            'requestId'=>'required|string|min:8|max:128',
            'id'=>'required|string|max:255',
            'decision'=>'required|in:approve,reject',
            'customerId'=>'exclude_unless:decision,approve|required|string|max:190',
            'reason'=>'exclude_unless:decision,reject|required|string|max:500',
        ]);
        $result = R19Store::commit($actor, 'direct-work-reviews:resolve', $input,
            fn (string $tx) => DirectWorkBilling::resolve($actor, $input, $tx));
        return $this->ok($result)->header('Cache-Control', 'private, no-store');
    }
}
