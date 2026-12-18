<?php

namespace App\Http\Controllers;

use App\Models\Package;
use App\Models\TrackingEvent;
use Illuminate\Http\Request;

class CustomerShipmentController extends ApiController
{
    /**
     * List customer shipments.
     */
    public function index(Request $request)
    {
        $customer = $request->user();

        $validated = $request->validate([
            'filter' => [
                'nullable',
                'string',
                'in:all,china_warehouse,in_transit,arrived_kh',
            ],
        ]);

        $filter = $validated['filter'] ?? 'all';

        $query = Package::query()
            ->where('customer_id', $customer->customer_id);

        switch ($filter) {
            case 'china_warehouse':
                $query->whereIn('status', [
                    'China Warehouse',
                    'Received China',
                    'Warehouse Received',
                    'Received at China Warehouse',
                ]);
                break;

            case 'in_transit':
                $query->whereIn('status', [
                    'In Transit',
                    'in_transit',
                ]);
                break;

            case 'arrived_kh':
                $query->whereIn('status', [
                    'Cambodia Warehouse',
                    'Arrived Cambodia',
                    'Arrived KH',
                ]);
                break;
        }

        $packages = $query
            ->latest('updated_at')
            ->get();

        $data = $packages->map(function (Package $package) {
            return [
                'tracking_number' => $package->tracking_number,

                'status' => $package->status,
                'status_label' => $package->status,

                'service_line' => $package->shipping_mode,
                'transport_mode' => $package->shipping_mode,
                'transport_label' => $package->shipping_mode,

                'origin_country' => 'China',
                'destination_country' => 'Cambodia',

                'origin_city' => $package->from_warehouse,
                'destination_city' => $package->to_warehouse,

                'warehouse' => $package->warehouse_location,

                'received_at' => $package->received_at,
                'date' => $package->shipping_date,

                'weight_kg' => $package->total_weight,
                'volume_cbm' => $package->total_cbm,

                'current_location' =>
                    $package->warehouse_location
                    ?: $package->to_warehouse,

                'eta' => $package->eta,

                'arrived_at' =>
                    $package->actual_arrival ?? null,

                'dimensions' => $this->formatDimensions(
                    $package->boxes
                ),

                'expected_date' => $package->eta,

                'container_number' =>
                    $package->china_container_number,

                'origin_name_kh' => null,
                'destination_name_kh' => 'ភ្នំពេញ',
            ];
        });

        return $this->ok($data);
    }

    /**
     * Shipment status counts.
     */
    public function counts(Request $request)
    {
        $customer = $request->user();

        $query = Package::query()
            ->where('customer_id', $customer->customer_id);

        return $this->ok([
            'all' => (clone $query)->count(),

            'in_transit' => (clone $query)
                ->whereIn('status', [
                    'In Transit',
                    'in_transit',
                ])
                ->count(),

            'arrived_kh' => (clone $query)
                ->whereIn('status', [
                    'Cambodia Warehouse',
                    'Arrived Cambodia',
                    'Arrived KH',
                ])
                ->count(),

            'china_warehouse' => (clone $query)
                ->whereIn('status', [
                    'China Warehouse',
                    'Received China',
                    'Warehouse Received',
                    'Received at China Warehouse',
                ])
                ->count(),
        ]);
    }

    /**
     * Shipment detail.
     */
    public function show(
        Request $request,
        string $trackingNumber
    ) {
        $customer = $request->user();

        $package = Package::with([
            'customer',
            'containers',
        ])
            ->where(
                'customer_id',
                $customer->customer_id
            )
            ->where(
                'tracking_number',
                $trackingNumber
            )
            ->first();

        if (!$package) {
            return $this->fail(
                'Shipment not found',
                [],
                404
            );
        }

        $tracking = TrackingEvent::forPackage($package)
            ->orderByDesc('event_at')
            ->orderByDesc('id')
            ->get();

        $container = $package->containers->first();

        $data = [
            'tracking_number' =>
                $package->tracking_number,

            'status' =>
                $package->status,

            'status_label' =>
                $package->status,

            'service_line' =>
                $package->shipping_mode,

            'transport_mode' =>
                $package->shipping_mode,

            'transport_label' =>
                $package->shipping_mode,

            'origin_country' => 'China',

            'destination_country' =>
                'Cambodia',

            'origin_city' =>
                $package->from_warehouse,

            'destination_city' =>
                $package->to_warehouse,

            'origin_name_kh' => null,

            'destination_name_kh' =>
                'ភ្នំពេញ',

            'warehouse' =>
                $package->warehouse_location,

            'current_location' =>
                $package->warehouse_location
                ?: (
                    $container?->current_location
                    ?: $package->to_warehouse
                ),

            'received_at' =>
                $package->received_at,

            'date' =>
                $package->shipping_date,

            'eta' =>
                $package->eta,

            'expected_date' =>
                $package->eta,

            'arrived_at' =>
                $package->actual_arrival
                ?? $container?->actual_arrival,

            'weight_kg' =>
                $package->total_weight,

            'volume_cbm' =>
                $package->total_cbm,

            'dimensions' =>
                $this->formatDimensions(
                    $package->boxes
                ),

            'container_number' =>
                $container?->container_number
                ?? $package->china_container_number,

            'container' =>
                $container
                    ? [
                        'container_number' =>
                            $container->container_number,

                        'container_type' =>
                            $container->container_type,

                        'status' =>
                            $container->status,

                        'current_location' =>
                            $container->current_location,

                        'origin' =>
                            $container->origin,

                        'destination' =>
                            $container->destination,

                        'departure_date' =>
                            $container->departure_date,

                        'estimated_arrival' =>
                            $container->estimated_arrival,

                        'actual_arrival' =>
                            $container->actual_arrival,
                    ]
                    : null,

            'tracking_events' =>
                $tracking
                    ->map(function ($event) {
                        return [
                            'status' =>
                                $event->status,

                            'location' =>
                                $event->location,

                            'warehouse' =>
                                $event->warehouse,

                            // Internal staff notes are not customer-facing.
                            'note' => null,

                            'event_at' =>
                                $event->event_at,
                        ];
                    })
                    ->values(),
        ];

        return $this->ok(
            $data,
            'Shipment detail retrieved successfully.'
        );
    }

    /**
     * Shipment tracking.
     *
     * This response matches the Flutter
     * TrackingInfo model and the Figma
     * 5-stage tracking UI.
     */
    public function tracking(
        Request $request,
        string $trackingNumber
    ) {
        $customer = $request->user();

        $package = Package::with('containers')
            ->where(
                'customer_id',
                $customer->customer_id
            )
            ->where(
                'tracking_number',
                $trackingNumber
            )
            ->first();

        if (!$package) {
            return $this->fail(
                'Shipment not found',
                [],
                404
            );
        }

        $events = TrackingEvent::forPackage($package)
            ->orderBy('event_at')
            ->orderBy('id')
            ->get();

        $container = $package->containers->first();

        /*
         * Keep the database workflow status intact.
         * Use transport events for the customer-facing tracking display.
         */
        $latestEvent = $events->last();

        $transportStatuses = [
            'Pending',
            'Loading',
            'Departed China',
            'In Transit',
            'Cambodia Port',
            'Customs',
            'Cambodia Warehouse',
            'Received',
            'Received at China Warehouse',
        ];

        $latestTransportEvent = $events->filter(function ($event) use ($transportStatuses) {
            return in_array((string) $event->status, $transportStatuses, true);
        })->last();

        $customerHasReceived = !empty($package->customer_received_at)
            || strtolower(trim((string) $package->delivery_status)) === 'customer received'
            || in_array(strtolower(trim((string) $package->status)), [
                'customer received',
                'delivered',
            ], true);

        $trackingDisplayStatus = $customerHasReceived
            ? ($package->delivery_status ?: $package->status)
            : ($latestTransportEvent?->status ?: $package->status);

        $currentLocation =
            ($latestTransportEvent?->location)
            ?: $package->warehouse_location
            ?: $container?->current_location
            ?: $package->to_warehouse;

        /*
         * Convert backend status
         * to the Figma 5-stage tracker.
         *
         * 1 = Picked Up
         * 2 = CN Hub
         * 3 = In Transit
         * 4 = Arrived KH
         * 5 = Delivered
         */
        $stage = $this->calculateTrackingStage(
            $trackingDisplayStatus
        );

        /*
         * Convert database tracking events
         * into Flutter TrackingEvent format.
         */
        $timeline = $events
            ->map(function ($event) {
                return [
                    'title' =>
                        $event->status,

                    'status' =>
                        $event->status,

                    'status_label' =>
                        $event->status,

                    'location' =>
                        $event->location,

                    'warehouse' =>
                        $event->warehouse,

                    // Do not expose internal free-text notes.
                    'note' => null,

                    'description' =>
                        $event->status,

                    'event_at' =>
                        $event->event_at,

                    'time' =>
                        $event->event_at,

                    'occurred_at' =>
                        $event->event_at,
                ];
            })
            ->values();

        return $this->ok([
            /*
             * Flutter TrackingInfo.shipment
             */
            'shipment' => [
                'tracking_number' =>
                    $package->tracking_number,

                'status' =>
                    $trackingDisplayStatus,

                'status_label' =>
                    $trackingDisplayStatus,

                'service_line' =>
                    $package->shipping_mode,

                'transport_mode' =>
                    $package->shipping_mode,

                'transport_label' =>
                    $package->shipping_mode,

                'origin_country' =>
                    'China',

                'destination_country' =>
                    'Cambodia',

                'origin_city' =>
                    $package->from_warehouse,

                'destination_city' =>
                    $package->to_warehouse,

                'origin_name_kh' =>
                    null,

                'destination_name_kh' =>
                    'ភ្នំពេញ',

                'warehouse' =>
                    $currentLocation,

                'current_location' =>
                    $currentLocation,

                'received_at' =>
                    $package->received_at,

                'date' =>
                    $package->shipping_date,

                'weight_kg' =>
                    $package->total_weight,

                'volume_cbm' =>
                    $package->total_cbm,

                'dimensions' =>
                    $this->formatDimensions(
                        $package->boxes
                    ),

                'eta' =>
                    $package->eta,

                'expected_date' =>
                    $package->eta,

                'arrived_at' =>
                    $package->actual_arrival
                    ?? $container?->actual_arrival,

                'container_number' =>
                    $container?->container_number
                    ?? $package->china_container_number,
            ],

            /*
             * Current status banner.
             */
            'current_title' =>
                $this->trackingStageTitle(
                    $stage
                ),

            'current_description' =>
                $trackingDisplayStatus,

            'current_time' =>
                $latestEvent?->event_at
                ?? $package->updated_at,

            'current_location' =>
                $currentLocation,

            /*
             * Figma 5-stage stepper.
             */
            'stage' =>
                $stage,

            'current_stage' =>
                $stage,

            'total_stages' =>
                5,

            /*
             * Tracking timeline.
             */
            'timeline' =>
                $timeline,

            /*
             * TrackingInfo.fromJson()
             * reads "events".
             */
            'events' =>
                $timeline,

            /*
             * Container information.
             */
            'container_number' =>
                $container?->container_number
                ?? $package->china_container_number,

            'container' =>
                $container
                    ? [
                        'container_number' =>
                            $container->container_number,

                        'container_type' =>
                            $container->container_type,

                        'status' =>
                            $container->status,

                        'current_location' =>
                            $container->current_location,

                        'origin' =>
                            $container->origin,

                        'destination' =>
                            $container->destination,

                        'departure_date' =>
                            $container->departure_date,

                        'estimated_arrival' =>
                            $container->estimated_arrival,

                        'actual_arrival' =>
                            $container->actual_arrival,
                    ]
                    : null,
        ], 'Shipment tracking retrieved successfully.');
    }

    /**
     * Convert backend package status
     * into Figma 5-stage tracking stage.
     */

    /**
     * Scan resolution is unavailable until the mobile API
     * contract and package ownership rules are verified.
     */
    public function resolveScan(Request $request)
    {
        return $this->fail(
            'Customer scanning is not available.',
            [],
            501
        );
    }

    /**
     * Recent scan history is unavailable until an
     * authenticated customer-scoped implementation exists.
     */
    public function recentScans(Request $request)
    {
        return $this->fail(
            'Customer scanning is not available.',
            [],
            501
        );
    }

    /**
     * Booking summary for the authenticated customer.
     */
    public function bookings(Request $request)
    {
        return $this->listingSummary($request);
    }

    /**
     * Report summary for the authenticated customer.
     */
    public function reports(Request $request)
    {
        return $this->listingSummary($request);
    }

    /**
     * Build the summary response expected by Flutter ListingSummary.
     */
    private function listingSummary(Request $request)
    {
        $customer = $request->user();

        $query = Package::query()
            ->where('customer_id', $customer->customer_id);

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
        ]);

        $search = trim($validated['search'] ?? '');

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('tracking_number', 'like', "%{$search}%")
                  ->orWhere('code', 'like', "%{$search}%")
                  ->orWhere('product_name', 'like', "%{$search}%");
            });
        }

        $all = (clone $query)->count();

        $inTransit = (clone $query)
            ->whereIn('status', ['In Transit', 'in_transit'])
            ->count();

        $arrived = (clone $query)
            ->whereIn('status', [
                'Cambodia Warehouse',
                'Arrived Cambodia',
                'Arrived KH',
                'arrived_kh',
            ])
            ->count();

        return $this->ok([
            'all' => $all,
            'in_transit' => $inTransit,
            'arrived' => $arrived,
            'total' => $all,
            'from' => $all > 0 ? 1 : 0,
            'to' => $all,
            'current_page' => 1,
            'last_page' => 1,
        ]);
    }

    private function calculateTrackingStage(
        ?string $status
    ): int {
        $normalized = strtolower(
            trim((string) $status)
        );

        return match (true) {
            in_array($normalized, [
                'delivered',
                'customer received',
                'customer_received',
                'customer received',
                'completed',
            ], true) => 5,

            in_array($normalized, [
                'cambodia warehouse',
                'arrived cambodia',
                'arrived kh',
                'arrived_kh',
                'ready for delivery',
                'out for delivery',
            ], true) => 4,

            in_array($normalized, [
                'in transit',
                'in_transit',
                'departed china',
                'cambodia port',
                'customs',
                'consolidated',
                'loaded',
                'loading',
            ], true) => 3,

            in_array($normalized, [
                'china warehouse',
                'received china',
                'warehouse received',
                'received at china warehouse',
                'receivedat china warehouse',
                'measurement completed',
                'received_china',
            ], true) => 2,

            default => 1,
        };
    }

    /**
     * Current title for Figma tracking banner.
     */
    private function trackingStageTitle(
        int $stage
    ): string {
        return match ($stage) {
            5 => 'ប្រគល់ជូន',
            4 => 'មកដល់ខ្មែរ',
            3 => 'កំពុងដឹក',
            2 => 'ឃ្លាំងចិន',
            default => 'ប្រមូលទំនិញ',
        };
    }

    /**
     * Format package box dimensions.
     */
    private function formatDimensions(
        $boxes
    ): ?string {
        if (
            !is_array($boxes)
            || empty($boxes)
        ) {
            return null;
        }

        $box = $boxes[0] ?? null;

        if (!is_array($box)) {
            return null;
        }

        $length = $box['length'] ?? null;
        $width = $box['width'] ?? null;
        $height = $box['height'] ?? null;

        if (
            $length === null
            || $width === null
            || $height === null
        ) {
            return null;
        }

        return "{$length} × {$width} × {$height} cm";
    }
}
