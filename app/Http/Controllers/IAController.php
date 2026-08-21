<?php

namespace App\Http\Controllers;


use App\Services\IAService;
use Illuminate\Http\Request;


class IAController extends Controller
{   
    public function __construct(protected IAService $iaService)
    {
    }

    public function process(Request $request)
    {
      $response = $this->iaService->process($request->input('message'));

      return response()->json(
        [
            'ia_result'=> $response
        ]);

    }
}