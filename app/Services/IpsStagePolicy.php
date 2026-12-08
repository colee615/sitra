<?php

namespace App\Services;

/** Operational labels are distinct from IPS container/customs state codes. */
class IpsStagePolicy
{
    public const CUSTOMS_HOLD_REASON = 65;

    public const TECHNICAL_EVENTS = [41, 60, 61, 62, 63, 64, 65, 66, 67, 79];
    public const BOLIVIAN_INBOUND_PROGRESS_EVENTS = [13, 32, 35, 36, 38, 39, 74, 75, 1251];
    // IA0, IA1 and IA9 authorize import; IA1 may still require duties to be collected.
    public const CUSTOMS_RELEASE_RETURN_STATUSES = ['IA0', 'IA1', 'IA9'];

    public function describe(int $event, ?int $state, bool $terminal = false): array
    {
        if ($state === 5 || $event === 37) {
            return ['key' => 'delivered', 'label' => 'Entregado', 'tone' => 'success'];
        }
        if ($event === 76 || $state === 4 || $terminal) {
            return ['key' => 'closed', 'label' => 'Operación cerrada', 'tone' => 'secondary'];
        }
        if ($state === 1 || in_array($event, [31, 34], true)) {
            return ['key' => 'customs', 'label' => 'En aduana', 'tone' => 'warning'];
        }
        [$key, $label, $tone] = match ($event) {
            30, 42, 43, 44 => ['exchange', 'En oficina de intercambio', 'info'],
            35, 72 => ['transport', 'Despachado a destino', 'info'],
            31 => ['customs', 'Enviado a Aduana', 'warning'],
            34 => ['customs', 'Información aduanera registrada', 'warning'],
            38 => ['customs_return', 'Retornado de Aduana', 'info'],
            32 => ['received', 'Recibido en oficina de entrega', 'primary'],
            75 => ['pickup', 'Disponible para retiro', 'primary'],
            74 => ['delivery', 'En reparto', 'primary'],
            39 => ['agent', 'Transferido al cartero', 'info'],
            36 => ['attempt', 'Intento de entrega fallido', 'warning'],
            71, 33 => ['sorting', 'En clasificación / ubicación interna', 'info'],
            13 => ['outbound_bag', 'En saca nacional (salida)', 'secondary'],
            70, 73 => ['held', 'Retenido en oficina', 'warning'],
            default => ['review', 'Consultar historial', 'secondary'],
        };

        return compact('key', 'label', 'tone');
    }

    public function isRouteMismatchReceiptCandidate(array $package, int $office): bool
    {
        $event = (int) ($package['operational_event_cd'] ?? $package['event_cd'] ?? 0);
        $state = isset($package['state_cd']) ? (int) $package['state_cd'] : null;
        $currentOffice = (int) ($package['operational_office_cd'] ?? $package['office_cd'] ?? 0);
        $nextOffice = isset($package['next_office_cd']) ? (int) $package['next_office_cd'] : null;

        return $office > 0 && ($package['destination_country'] ?? '') === 'BO'
            && empty($package['terminal'])
            && match ($event) {
                13 => $state === 6,
                30, 32, 38 => $state === 0,
                33, 35, 42, 43, 44, 71, 72 => in_array($state, [0, 2, 3, 6], true),
                default => false,
            }
            && $currentOffice > 0
            && $currentOffice !== $office
            && (! in_array($event, [13, 35, 72], true) || $nextOffice !== $office);
    }

    public function crossOfficeCustomsReceiptAction(array $package, int $office): ?string
    {
        $event = (int) ($package['operational_event_cd'] ?? $package['event_cd'] ?? 0);
        $currentOffice = (int) ($package['operational_office_cd'] ?? $package['office_cd'] ?? 0);
        $country = $package['destination_country'] ?? '';
        $release = strtoupper(trim((string) ($package['customs_release_status_cd'] ?? '')));

        if ($office < 1 || $currentOffice < 1 || $currentOffice === $office || ! empty($package['terminal'])
            || (int) ($package['state_cd'] ?? -1) !== 1 || ! in_array($country, ['', config('ips.destination_country')], true)) {
            return null;
        }

        if ($event === 34 && in_array($release, self::CUSTOMS_RELEASE_RETURN_STATUSES, true)) {
            return $country === config('ips.destination_country') && ! empty($package['receptacle_pid']) ? 'CUSTOMS_RETURN' : null;
        }

        return in_array($event, [31, 34, 1251], true) && $release === '' ? 'CUSTOMS_HOLD' : null;
    }

    /**
     * An international item with no registered destination may be received
     * only as a physically confirmed event 32 at an office explicitly chosen
     * by the operator. This is not a route repair and must not infer a country.
     */
    public function isUnregisteredDestinationReceiptCandidate(array $package): bool
    {
        $event = (int) ($package['operational_event_cd'] ?? $package['event_cd'] ?? 0);
        $state = isset($package['state_cd']) ? (int) $package['state_cd'] : null;
        $origin = strtoupper(trim((string) ($package['origin_country'] ?? '')));

        return $event === 30
            && $state === 0
            && trim((string) ($package['destination_country'] ?? '')) === ''
            && empty($package['destination_country_inferred'])
            && $origin !== ''
            && $origin !== config('ips.destination_country')
            && empty($package['terminal']);
    }

    public function requiresBolivianDestinationConfirmation(array $package, int $office): bool
    {
        $destination = config('ips.destination_country');
        $recorded = strtoupper(trim((string) ($package['destination_country'] ?? '')));
        $origin = strtoupper(trim((string) ($package['origin_country'] ?? '')));
        $sourceOffice = (int) ($package['operational_office_cd'] ?? $package['office_cd'] ?? 0);

        return $office > 0 && $sourceOffice > 0 && $sourceOffice !== $office
            && (int) ($package['operational_event_cd'] ?? $package['event_cd'] ?? 0) === 13
            && (int) ($package['state_cd'] ?? -1) === 6
            && (int) ($package['next_office_cd'] ?? 0) === $office
            && in_array($office, array_map('intval', $package['receipt_office_cds'] ?? []), true)
            && $recorded !== $destination && $origin !== '' && $origin !== $destination
            && empty($package['terminal']);
    }

    public function actions(
        array $package,
        int $office,
        bool $routeMismatchConfirmed = false,
        bool $unregisteredDestinationReceiptConfirmed = false
    ): array
    {
        $actions = $this->postalActions($package, $office, $routeMismatchConfirmed, $unregisteredDestinationReceiptConfirmed);
        if ($this->canDeliverAfterCustoms($package, $office)) {
            $actions[] = 'DELIVER_AFTER_CUSTOMS';
        }

        return $actions;
    }

    public function canDeliverAfterCustoms(array $package, int $office): bool
    {
        $event = (int) ($package['operational_event_cd'] ?? $package['event_cd'] ?? 0);
        $currentOffice = (int) ($package['operational_office_cd'] ?? $package['office_cd'] ?? 0);
        $release = strtoupper(trim((string) ($package['customs_release_status_cd'] ?? '')));

        return $office > 0
            && $currentOffice === $office
            && in_array($event, [31, 34], true)
            && (int) ($package['state_cd'] ?? -1) === 1
            && empty($package['terminal'])
            && in_array($package['destination_country'] ?? '', ['', config('ips.destination_country')], true)
            && ($release === '' || in_array($release, self::CUSTOMS_RELEASE_RETURN_STATUSES, true));
    }

    private function postalActions(array $package, int $office, bool $routeMismatchConfirmed, bool $unregisteredDestinationReceiptConfirmed): array
    {
        $event = (int) ($package['operational_event_cd'] ?? $package['event_cd']);
        $state = $package['state_cd'];
        $currentOffice = (int) ($package['operational_office_cd'] ?? $package['office_cd']);
        $next = $package['next_office_cd'] ?? null;
        $customsReturnOffices = array_map('intval', (array) ($package['customs_return_office_cds'] ?? []));
        $customsReturnAtOffice = in_array($office, $customsReturnOffices, true);
        if ($unregisteredDestinationReceiptConfirmed
            && $office > 0
            && $this->isUnregisteredDestinationReceiptCandidate($package)) {
            return ['EMG'];
        }
        if (! empty($package['legacy_customs_return']) && $event === 34 && $state === 1) {
            return $this->allowsLegacyCustomsReturn($package, $office) ? ['CUSTOMS_RETURN'] : [];
        }
        if ($event === 31 && $state === 1 && $office > 0 && empty($package['terminal'])
            && in_array($package['destination_country'] ?? '', ['', 'BO'], true)
            && ($next === null || in_array($office, [$currentOffice, (int) $next], true))) {
            if (($package['destination_country'] ?? '') === 'BO' && $currentOffice === $office) {
                return $customsReturnAtOffice ? ['CUSTOMS_HOLD', 'CUSTOMS_INFO', 'CUSTOMS_RETURN'] : ['CUSTOMS_HOLD', 'CUSTOMS_INFO'];
            }

            return ['CUSTOMS_HOLD'];
        }
        if (($package['destination_country'] ?? '') === 'BO' && empty($package['terminal'])) {
            if (($package['origin_country'] ?? '') !== 'BO'
                && in_array($event, config('ips.exchange_receipt_candidate_events', []), true)
                && in_array($state, [0, 2, 3], true)
                && in_array($office, $package['exchange_office_cds'] ?? [], true)) {
                return ['EMR'];
            }
            if ($event === 30 && $state === 0 && $currentOffice === $office
                && in_array($office, $package['exchange_office_cds'] ?? [], true)) {
                return ['EDN', 'CUSTOMS_PRESENT'];
            }
            if ($event === 1251 && $state === 1 && $currentOffice === $office) {
                // The return belongs to the office where the associated sack is open.
                return $customsReturnAtOffice ? ['CUSTOMS_RETURN'] : [];
            }
            if ($event === 1251 && $state === 1 && $currentOffice !== $office && $next !== null && (int) $next === $office) {
                // A national sack can carry a customs-observed LX item to its destination.
                // The destination operator records the actual customs outcome (34).
                return ['CUSTOMS_INFO'];
            }
            if ($event === 34 && $state === 1) {
                if (! empty($package['destination_customs_route'])) {
                    $status = strtoupper(trim((string) ($package['customs_release_status_cd'] ?? '')));
                    if ($currentOffice !== $office
                        || ($status !== '' && ! in_array($status, self::CUSTOMS_RELEASE_RETURN_STATUSES, true))) {
                        return [];
                    }

                    // Older event 34 records may omit the outcome code. Event 38 still requires physical confirmation.
                    return ['CUSTOMS_RETURN'];
                }

                // Some offices register event 34 after a customs-observed item was routed
                // through another Bolivian office. If the current event is recorded here,
                // let this office record event 38 after confirming the physical return.
                if ($this->allowsPhysicalCustomsReturnAtOffice($package, $office)) {
                    return ['CUSTOMS_RETURN'];
                }

                return $customsReturnAtOffice ? ['CUSTOMS_RETURN'] : [];
            }
            if ($event === 38 && $state === 0 && $currentOffice === $office) {
                return ['EDN', 'EMG'];
            }
            if ($event === 35 && $state === 0 && $currentOffice === $office && $next !== null) {
                return ['EIB'];
            }
            if ($event === 13 && $state === 6
                && in_array($office, $package['receipt_office_cds'] ?? [], true)) {
                return ['EMG'];
            }
        }
        if (($package['destination_country'] ?? '') !== 'BO' || ! empty($package['terminal']) || in_array($state, [1, 4, 5, 7], true)) {
            return [];
        }
        // A dispatch belongs to its destination for receipt, never to its sending office.
        $receiptOffice = in_array($event, [35, 72], true) ? $next : $currentOffice;
        $actions = [];
        if ($currentOffice === $office && in_array($state, [0, 8], true)
            && in_array($event, [36, 39, 74, 75], true)
            && ! \App\Support\IpsDeliveryReceipt::confirmed($package, $office)) {
            $actions[] = 'EMG';
        }
        if (in_array($event, [33, 35, 38, 42, 43, 44, 71, 72], true)
            && $receiptOffice !== null && (int) $receiptOffice === $office
            && (! in_array($event, [35, 72], true) || $currentOffice !== $office)
            && in_array($state, [0, 2, 3, 6], true)) {
            $actions[] = 'EMG';
        }
        if ($currentOffice === $office && $state === 0 && in_array($event, [32, 36], true)) {
            if ($event === 32) {
                $actions[] = 'EDH';
                $actions[] = 'CUSTOMS_PRESENT';
            }
            $actions[] = 'HANDOVER_AGENT';
            if ($event === 36 && \App\Support\IpsDeliveryReceipt::confirmed($package, $office)) {
                $actions[] = 'DELIVER_AFTER_ATTEMPT';
            }
        }
        if ($currentOffice === $office && $state === 0 && $event === 39) {
            $actions[] = 'EDG';
        }
        if ($currentOffice === $office && $state === 0 && $event === 75) {
            $actions[] = 'EMI';
        }
        if ($currentOffice === $office && in_array($state, [0, 8], true)
            && in_array($event, [32, 74, 75], true)) {
            $actions[] = 'EMI';
        }
        if ($currentOffice === $office && in_array($state, [0, 8], true) && $event === 74) {
            $actions[] = 'EMH';
        }

        if ($routeMismatchConfirmed && $this->isRouteMismatchReceiptCandidate($package, $office)) {
            $actions[] = 'EMG';
        }

        if (! \App\Support\IpsDeliveryReceipt::confirmed($package, $office)) {
            $actions = array_values(array_diff($actions, ['EMI']));
        }

        return $actions;
    }

    public function allowsLegacyCustomsReturn(array $package, int $office): bool
    {
        $status = strtoupper(trim((string) ($package['customs_release_status_cd'] ?? '')));

        return ! empty($package['legacy_customs_return'])
            && empty($package['terminal'])
            && ! empty($package['receptacle_pid'])
            && (int) ($package['operational_event_cd'] ?? $package['event_cd'] ?? 0) === 34
            && (int) ($package['state_cd'] ?? -1) === 1
            && $office > 0 && (int) ($package['operational_office_cd'] ?? $package['office_cd'] ?? 0) === $office
            && in_array($package['destination_country'] ?? '', ['', config('ips.destination_country')], true)
            && ($status === '' || in_array($status, self::CUSTOMS_RELEASE_RETURN_STATUSES, true));
    }

    public function allowsPhysicalCustomsReturnAtOffice(array $package, int $office): bool
    {
        $status = strtoupper(trim((string) ($package['customs_release_status_cd'] ?? '')));

        return empty($package['terminal'])
            && ! empty($package['receptacle_pid'])
            && (int) ($package['operational_event_cd'] ?? $package['event_cd'] ?? 0) === 34
            && (int) ($package['state_cd'] ?? -1) === 1
            && $office > 0 && (int) ($package['operational_office_cd'] ?? $package['office_cd'] ?? 0) === $office
            && ($package['destination_country'] ?? '') === config('ips.destination_country')
            && ($status === '' || in_array($status, self::CUSTOMS_RELEASE_RETURN_STATUSES, true));
    }

    public function inferDeliveryMode(array $package): ?string
    {
        $event = (int) ($package['operational_event_cd'] ?? $package['event_cd'] ?? 0);
        $state = isset($package['state_cd']) ? (int) $package['state_cd'] : null;

        if ($state === 1 && in_array($event, [31, 34], true)) {
            return 'NO_DOMICILIARIA';
        }

        return match ($event) {
            36, 39, 67, 74 => 'DOMICILIARIA',
            73, 75 => 'NO_DOMICILIARIA',
            default => null,
        };
    }
}
