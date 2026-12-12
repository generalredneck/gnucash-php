<?php

namespace App\Http\Controllers;

use App\Gnucash\Health\HealthService;

class HealthController extends Controller
{
    public function __invoke(HealthService $health)
    {
        $results = $health->run();

        return view('health', ['results' => $results, 'summary' => HealthService::summarize($results)]);
    }
}
