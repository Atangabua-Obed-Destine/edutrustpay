<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\VerifyInstitutionSignature;
use App\Services\IndicatorService;
use EdutrustPay\Contract\Canonical;
use Illuminate\Http\Request;

/**
 * GET /api/v1/indicators (contract 1.6): the datasets and indicators assigned
 * to the calling institution, with the catalogue's version. Signed like a
 * report, signing "GET /api/v1/indicators" in place of a body. The facility
 * pulls it daily and keeps it, so it works offline between pulls.
 */
class IndicatorCatalogueController extends Controller
{
    public function show(Request $request, IndicatorService $indicators)
    {
        $institution = $request->attributes->get(VerifyInstitutionSignature::INSTITUTION);

        return response(Canonical::encode($indicators->catalogueFor($institution)), 200, ['Content-Type' => 'application/json']);
    }
}
