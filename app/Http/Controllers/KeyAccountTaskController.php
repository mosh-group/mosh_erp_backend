<?php

namespace App\Http\Controllers;

use App\Support\KeyAccountTaskFlow;
use Illuminate\Http\Request;

final class KeyAccountTaskController extends Controller
{
    public function index(Request $request)
    {
        return $this->ok(KeyAccountTaskFlow::index($request->user()))->header('Cache-Control', 'private, no-store');
    }

    public function perform(Request $request, string $task)
    {
        $input = $request->validate([
            'command' => 'required|in:route,send,approve',
            'destination' => 'required_if:command,route|prohibited_unless:command,route|in:design,photo,publishing',
            'version' => 'required|integer|min:1',
            'requestId' => 'required|string|min:8|max:128',
        ]);
        return $this->ok(KeyAccountTaskFlow::perform($request->user(), $task, $input));
    }
}
