<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\ShippingRate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ShippingController extends Controller
{
    private function getStore()
    {
        return Auth::user()->currentStore();
    }

    public function index()
    {
        $store = $this->getStore();
        $rates = $store->shippingRates()->orderBy('country_code')->get();
        $countries = app(\App\Services\Geo\GeoCatalog::class)->countries();
        return view('dashboard.shipping.index', compact('store', 'rates', 'countries'));
    }

    public function store(Request $request)
    {
        $store = $this->getStore();

        $request->validate([
            'country_code' => 'required|string|max:3',
            'state'        => 'nullable|string|max:100',
            'cost'         => 'required|numeric|min:0',
        ]);

        $country = strtoupper($request->country_code);
        $geo = app(\App\Services\Geo\GeoCatalog::class);
        if ($country !== 'ALL' && !$geo->isValidCountry($country)) {
            return back()->withErrors(['country_code' => 'Ese país no existe.'])->withInput();
        }
        $state = $country === 'ALL' ? null : $geo->canonical($country, $request->state);
        if ($state && !$geo->isValidState($country, $state)) {
            return back()->withErrors(['state' => 'Ese departamento/estado no existe para el país elegido.'])->withInput();
        }

        // One rate per destination: re-saving a zone updates its cost instead of duplicating it.
        $store->shippingRates()->updateOrCreate(
            ['country_code' => $country, 'state' => $state],
            ['cost' => $request->cost, 'is_active' => true],
        );

        return back()->with('success', 'Tarifa de envío guardada correctamente.');
    }

    /**
     * General shipping rules (they used to live in Mi tienda): where the store sells, the single
     * rate for all of Peru and per country, express delivery, free shipping and the bulk discount.
     */
    public function updateSettings(Request $request)
    {
        $store = $this->getStore();
        $countries = array_keys(\App\Helpers\CurrencyHelper::supportedCountries());

        $request->validate([
            'enabled_countries'          => 'nullable|array',
            'enabled_countries.*'        => ['string', \Illuminate\Validation\Rule::in($countries)],
            'country_shipping_costs'     => 'nullable|array',
            'country_shipping_costs.*'   => 'nullable|numeric|min:0',
            'national_shipping_cost'     => 'nullable|numeric|min:0',
            'is_express_shipping_enabled' => 'nullable|boolean',
            'express_shipping_cost'      => 'nullable|numeric|min:0',
            'free_shipping_min_quantity' => 'nullable|integer|min:1',
            'free_shipping_min_amount'   => 'nullable|numeric|min:0',
            'bulk_discount_min_quantity' => 'nullable|integer|min:1',
            'bulk_discount_type'         => 'nullable|string|in:percentage,fixed',
            'bulk_discount_value'        => 'nullable|numeric|min:0',
        ]);

        $enabled = (array) $request->input('enabled_countries', []);
        $enabled[] = 'PE'; // Peru is always the base country.
        $enabled = array_values(array_unique(array_map('strtoupper', $enabled)));

        // Only enabled countries keep a cost; empty means "use the Zonas de envío rate".
        $costs = [];
        foreach ((array) $request->input('country_shipping_costs', []) as $code => $cost) {
            $code = strtoupper($code);
            if ($code !== 'PE' && in_array($code, $enabled, true) && $cost !== null && $cost !== '' && is_numeric($cost)) {
                $costs[$code] = round((float) $cost, 2);
            }
        }

        $express = $request->boolean('is_express_shipping_enabled');
        $free = $request->boolean('free_shipping_enabled');
        $bulk = $request->boolean('bulk_discount_enabled');
        $num = fn (string $field) => $request->filled($field) ? $request->input($field) : null;

        $store->update([
            'enabled_countries'           => $enabled,
            'country_shipping_costs'      => $costs,
            // NULL (not 0) when empty: 0 means "always free", NULL means "use Zonas de envío".
            'national_shipping_cost'      => $num('national_shipping_cost'),
            'is_express_shipping_enabled' => $express,
            'express_shipping_cost'       => $express ? ($num('express_shipping_cost') ?? 0) : $store->express_shipping_cost,
            'free_shipping_min_quantity'  => $free ? $num('free_shipping_min_quantity') : null,
            'free_shipping_min_amount'    => $free ? $num('free_shipping_min_amount') : null,
            'bulk_discount_min_quantity'  => $bulk ? $num('bulk_discount_min_quantity') : null,
            'bulk_discount_type'          => $bulk ? ($request->input('bulk_discount_type') ?: 'percentage') : null,
            'bulk_discount_value'         => $bulk ? $num('bulk_discount_value') : null,
        ]);

        return back()->with('success', 'Reglas de envío guardadas.');
    }

    public function destroy(ShippingRate $shipping)
    {
        if ($shipping->store_id !== $this->getStore()->id) {
            abort(403);
        }
        $shipping->delete();
        return back()->with('success', 'Tarifa eliminada.');
    }
}
