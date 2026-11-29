<?php

namespace App\Http\Controllers;

use App\Services\UnassignedBookingFinder;
use App\Services\UnassignedPaymentFinder;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * "Nicht zugeordnete Buchungen": Termine sichtbarer Rechnungen bis heute, deren
 * Kostenzeilen nicht den Sollbetrag ergeben (siehe UnassignedBookingFinder), und
 * Zahlungen ohne Kategorie (siehe UnassignedPaymentFinder).
 */
class UnassignedBookingController extends Controller
{
    public function index(Request $request, UnassignedBookingFinder $finder, UnassignedPaymentFinder $payments): View
    {
        return view('unassigned-bookings.index', [
            'rows' => $finder->find($request->user()),
            'payments' => $payments->find($request->user()),
        ]);
    }
}
