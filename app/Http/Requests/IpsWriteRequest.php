<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class IpsWriteRequest extends FormRequest
{
    public function authorize(): bool
    {
        if (! $this->user()?->hasRole('admin')) {
            return false;
        }
        if ($this->is('api/*') && $this->input('event') === 'EMI') {
            return $this->user()->tokenCan('ips.deliver')
                && (! $this->boolean('customs_counter_delivery_confirmed') || $this->user()->tokenCan('ips.events'));
        }

        return true;
    }

    protected function prepareForValidation(): void
    {
        $occurredAt = $this->input('occurred_at');
        if (is_string($occurredAt) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2})?$/', $occurredAt) === 1) {
            $format = strlen($occurredAt) === 16 ? 'Y-m-d\\TH:i' : 'Y-m-d\\TH:i:s';
            try {
                $occurredAt = Carbon::createFromFormat($format, $occurredAt, config('ips.operation_timezone', 'America/La_Paz'))
                    ->format('Y-m-d\\TH:i:sP');
            } catch (\Throwable) {
                // Let validation report malformed local timestamps.
            }
        }

        $normalized = [
            'codigo' => strtoupper(trim((string) ($this->route('codigo') ?? $this->input('codigo')))),
            'event' => $this->route()->defaults['ips_event'] ?? strtoupper(trim((string) $this->input('event'))),
            'idempotency_key' => $this->header('Idempotency-Key') ?? $this->input('idempotency_key'),
        ];
        if ($occurredAt !== null) $normalized['occurred_at'] = $occurredAt;
        $this->merge($normalized);
    }

    public function rules(): array
    {
        $creating = ($this->route()->defaults['ips_action'] ?? '') === 'create';
        $receptacleAction = ($this->route()->defaults['ips_action'] ?? '') === 'receptacle';
        $delivery = ! $creating && $this->input('event') === 'EMI';
        $customsDelivery = $delivery && $this->boolean('customs_counter_delivery_confirmed');
        $confirmBolivianDestination = $this->boolean('bolivian_destination_confirmed');
        $inboundReceipt = in_array($this->input('event'), ['EMR', 'EMD'], true);
        $requiresReceptacle = $inboundReceipt || $this->input('event') === 'CUSTOMS_RETURN';
        $receptacleEvent = $receptacleAction ? array_keys(config('ips.receptacle_events', [])) : [];

        return [
            'idempotency_key' => ['required', 'string', 'min:8', 'max:128', 'regex:/^[A-Za-z0-9_.:-]+$/'],
            'codigo' => ['required', 'string', 'max:35', 'regex:/^[A-Z0-9][A-Z0-9-]*$/'],
            'mailitm_pid' => [$creating || $receptacleAction ? 'prohibited' : 'nullable', 'uuid'],
            'event' => ['required', Rule::in($creating ? ['EMA', 'EMD', 'EMG'] : ($receptacleAction ? $receptacleEvent : array_keys(config('ips.events'))))],
            'occurred_at' => [$delivery ? 'sometimes' : 'required', 'date_format:Y-m-d\TH:i:sP', 'before_or_equal:now'],
            'office_cd' => [$delivery ? 'sometimes' : 'required', 'integer', 'min:0', 'max:32767'],
            'expected_event_cd' => [$creating ? 'prohibited' : ($delivery && ! $customsDelivery ? 'sometimes' : 'required'), 'integer'],
            'expected_event_at' => [$creating ? 'prohibited' : ($delivery && ! $customsDelivery ? 'sometimes' : 'required'), 'date_format:Y-m-d\TH:i:sP,Y-m-d\TH:i:s.vP'],
            'next_office_cd' => [Rule::requiredIf($this->input('event') === 'EDN'), 'nullable', 'integer', 'min:0', 'max:32767'],
            'domestic_receptacle_pid' => [Rule::requiredIf($this->input('event') === 'EIB'), 'nullable', 'uuid'],
            'receptacle_pid' => [Rule::requiredIf($requiresReceptacle), 'nullable', Rule::prohibitedIf(($creating && $this->input('event') === 'EMG') || (! $creating && ! in_array($this->input('event'), ['EMR', 'CUSTOMS_RETURN'], true))), 'uuid'],
            'signatory' => ['nullable', 'string', 'max:64'],
            'delivery_mode' => [$delivery ? 'sometimes' : Rule::requiredIf($this->input('event') === 'EMI'), 'nullable', Rule::in(['DOMICILIARIA', 'NO_DOMICILIARIA'])],
            'delivery_attempt_return_confirmed' => [Rule::prohibitedIf(! $delivery), 'sometimes', 'boolean', 'accepted'],
            'customs_counter_delivery_confirmed' => [Rule::prohibitedIf(! $delivery || ! $this->is('api/*')), 'sometimes', 'boolean', 'accepted'],
            'delivery_agent_cd' => [Rule::requiredIf($this->input('event') === 'HANDOVER_AGENT'), 'nullable', 'string', 'size:2', 'regex:/^[A-Za-z0-9]{2}$/'],
            'customs_office_cd' => [Rule::requiredIf($this->input('event') === 'CUSTOMS_PRESENT'), 'nullable', 'integer', 'min:1', 'max:32767'],
            'customs_office_type_cd' => [Rule::requiredIf($this->input('event') === 'CUSTOMS_PRESENT'), 'nullable', 'string', 'max:3', 'regex:/^[A-Za-z0-9]+$/'],
            'customs_release_status_cd' => [Rule::requiredIf($this->input('event') === 'CUSTOMS_INFO'), Rule::prohibitedIf($this->input('event') === 'CUSTOMS_HOLD'), 'nullable', 'string', 'max:3', 'regex:/^[A-Za-z0-9]+$/'],
            'customs_return_confirmed' => ['prohibited'],
            'customs_return_destination_confirmed' => [Rule::prohibitedIf($this->input('event') !== 'CUSTOMS_RETURN'), 'sometimes', 'boolean', 'accepted'],
            'cross_office_customs_receipt_confirmed' => [Rule::prohibitedIf(! in_array($this->input('event'), ['CUSTOMS_HOLD', 'CUSTOMS_RETURN'], true)), 'sometimes', 'boolean', 'accepted'],
            'time_reason' => ['nullable', 'string', 'max:255'],
            'actor_user_pid' => [$this->input('event') === 'CUSTOMS_HOLD' || $customsDelivery || $confirmBolivianDestination || $this->boolean('cross_office_customs_receipt_confirmed') || $this->boolean('route_mismatch_confirmed') || $this->boolean('manual_receipt_confirmed') ? 'required' : 'sometimes', 'integer', 'min:1', 'max:32767'],
            'external_actor_id' => ['sometimes', 'string', 'max:80'],
            'physical_receipt_confirmed' => [
                Rule::excludeIf(! in_array($this->input('event'), ['EMG', 'EMR', 'EMD', 'CUSTOMS_INFO', 'CUSTOMS_HOLD', 'CUSTOMS_RETURN', 'RECEPTACLE_RECEIVE'], true)),
                $this->input('event') === 'CUSTOMS_HOLD' ? 'required' : 'sometimes',
                Rule::requiredIf(in_array($this->input('event'), ['EMG', 'EMR', 'EMD', 'CUSTOMS_RETURN', 'RECEPTACLE_RECEIVE'], true)),
                'boolean', 'accepted',
            ],
            'route_mismatch_confirmed' => [Rule::prohibitedIf($this->input('event') !== 'EMG'), 'sometimes', 'boolean', 'accepted'],
            'manual_receipt_confirmed' => [Rule::prohibitedIf($creating || $this->input('event') !== 'EMG'), 'sometimes', 'boolean', 'accepted'],
            'unregistered_destination_receipt_confirmed' => [Rule::prohibitedIf($this->input('event') !== 'EMG'), 'sometimes', 'boolean', 'accepted'],
            'bolivian_destination_confirmed' => [Rule::prohibitedIf($creating || $this->input('event') !== 'EMG'), 'sometimes', 'boolean', 'accepted'],
            'physical_return_confirmed' => [Rule::excludeIf($this->input('event') !== 'HANDOVER_AGENT'), 'sometimes', 'boolean', 'accepted'],
            'delivery_location' => ['nullable', 'string', 'max:25'],
            'non_delivery_reason' => [Rule::requiredIf($this->input('event') === 'EMH'), 'nullable', 'integer', 'min:1'],
            'non_delivery_measure' => [Rule::requiredIf($this->input('event') === 'EMH'), 'nullable', 'string', 'size:1'],
            'mail_class' => [$creating ? 'required' : 'prohibited', 'string', 'size:1'],
            'origin_country' => [$creating ? 'required' : 'prohibited', 'string', 'regex:/^[A-Z]{2}$/'],
            'destination_country' => [$creating ? 'required' : 'prohibited', 'string', 'regex:/^[A-Z]{2}$/'],
            'weight_kg' => [$creating ? 'required' : 'prohibited', 'numeric', 'gt:0', 'max:999.999', 'decimal:0,3'],
            'condition_cd' => [Rule::requiredIf(in_array($this->input('event'), ['EMR', 'EMD'], true)), 'nullable', 'integer', 'min:1', Rule::prohibitedIf(! in_array($this->input('event'), ['EMR', 'EMD'], true))],
            'sender' => [$creating ? 'required' : 'prohibited', 'array:name,address,city,country,postcode,phone,email'],
            'recipient' => [$creating ? 'required' : 'prohibited', 'array:name,address,city,country,postcode,phone,email'],
            'sender.name' => ['required_with:sender', 'string', 'max:64'],
            'recipient.name' => ['required_with:recipient', 'string', 'max:64'],
            'sender.address' => ['required_with:sender', 'string', 'max:105'],
            'recipient.address' => ['required_with:recipient', 'string', 'max:105'],
            'sender.city' => ['required_with:sender', 'string', 'max:32'],
            'recipient.city' => ['required_with:recipient', 'string', 'max:32'],
            'sender.country' => ['required_with:sender', 'regex:/^[A-Z]{2}$/'],
            'recipient.country' => ['required_with:recipient', 'regex:/^[A-Z]{2}$/'],
            'sender.postcode' => ['nullable', 'string', 'max:20'],
            'recipient.postcode' => ['nullable', 'string', 'max:20'],
            'sender.phone' => ['nullable', 'string', 'max:64'],
            'recipient.phone' => ['nullable', 'string', 'max:64'],
            'sender.email' => ['nullable', 'email', 'max:64'],
            'recipient.email' => ['nullable', 'email', 'max:64'],
        ];
    }
}
