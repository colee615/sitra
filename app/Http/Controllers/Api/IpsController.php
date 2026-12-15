<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\IpsOperationException;
use App\Http\Controllers\Controller;
use App\Http\Requests\IpsWriteRequest;
use App\Services\IpsOperationService;
use App\Services\IpsRepository;
use App\Services\IpsStagePolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class IpsController extends Controller
{
    public function index(Request $request, IpsRepository $ips)
    {
        $filters = $request->validate(self::filterRules());
        if (isset($filters['code_search_mode'])) {
            $code = trim((string) ($filters['q'] ?? ''));
            $scopedStatus = in_array($filters['status'] ?? null, ['pending', 'reception'], true)
                || (($filters['status'] ?? null) === 'warehouse' && isset($filters['action_cd']))
                || (($filters['status'] ?? null) === 'all' && ! empty($filters['event_cd']));
            if (strlen($code) < 6 || preg_match('/^[A-Za-z0-9-]+$/', $code) !== 1
                || (int) ($filters['office_cd'] ?? 0) < 1 || ! $scopedStatus) {
                throw ValidationException::withMessages([
                    'q' => 'La búsqueda de códigos similares requiere al menos 6 caracteres y un flujo con oficina definida.',
                ]);
            }
            $filters['q'] = strtoupper($code);
        }
        if (isset($filters['delivery_agent_cd'])
            && (($filters['status'] ?? null) !== 'warehouse' || ! isset($filters['office_cd']))) {
            throw ValidationException::withMessages([
                'delivery_agent_cd' => 'Filtra por oficina y por paquetes de almacén para consultar la bandeja de un cartero.',
            ]);
        }
        if (isset($filters['recipient_address_q'])
            && (($filters['status'] ?? null) !== 'warehouse' || ! isset($filters['office_cd']))) {
            throw ValidationException::withMessages([
                'recipient_address_q' => 'Busca por destinatario o dirección dentro de una oficina y de los paquetes de almacén.',
            ]);
        }
        if (isset($filters['local_codes']) && ! isset($filters['recipient_address_q'])) {
            throw ValidationException::withMessages([
                'local_codes' => 'Los códigos locales solo pueden acompañar una búsqueda de destinatario o dirección.',
            ]);
        }
        if (isset($filters['delivery_agent_cd'])) {
            $filters['delivery_agent_cd'] = strtoupper($filters['delivery_agent_cd']);
        }
        if (isset($filters['recipient_address_q'])) {
            $filters['recipient_address_q'] = trim($filters['recipient_address_q']);
        }
        if (isset($filters['local_codes'])) {
            $filters['local_codes'] = array_values(array_unique(array_map(
                fn ($code) => strtoupper(trim($code)),
                $filters['local_codes']
            )));
        }
        if ($request->route()->defaults['ips_pending'] ?? false) {
            $filters['status'] = 'pending';
        }

        return $this->respond(fn () => $ips->packages($filters));
    }

    public static function filterRules(): array
    {
        return [
            'status' => ['nullable', 'in:all,pending,reception,returns,delivered,warehouse'],
            'q' => ['nullable', 'string', 'max:35'],
            'code_search_mode' => ['nullable', 'in:similar'],
            'recipient_address_q' => ['nullable', 'string', 'min:2', 'max:100'],
            'local_codes' => ['nullable', 'array', 'max:50000'],
            'local_codes.*' => ['string', 'max:35', 'regex:/^[A-Za-z0-9-]+$/'],
            'office_cd' => ['nullable', 'integer', 'min:0', 'max:32767'],
            'event_cd' => ['nullable'],
            'event_cd.*' => ['integer', 'min:1', 'max:32767'],
            'action_cd' => ['nullable', 'in:EDH,HANDOVER_AGENT,EDG,EMH,EMI'],
            'actor_user_pid' => ['nullable', 'integer', 'min:1', 'max:32767'],
            'delivery_agent_cd' => ['nullable', 'string', 'size:2', 'regex:/^[A-Za-z0-9]{2}$/'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'from' => ['nullable', 'date_format:Y-m-d\TH:i:sP'],
            'to' => ['nullable', 'date_format:Y-m-d\TH:i:sP', 'after_or_equal:from'],
        ];
    }

    public function show(Request $request, string $codigo, IpsRepository $ips, IpsOperationService $operations)
    {
        $filters = $request->validate([
            'office_cd' => ['nullable', 'integer', 'min:0', 'max:32767'],
            'mailitm_pid' => ['nullable', 'uuid'],
        ]);
        return $this->respond(function () use ($codigo, $ips, $operations, $filters) {
            $code = strtoupper(trim($codigo));
            $detail = $ips->detail($code, $filters['mailitm_pid'] ?? null);
            // IPS event 37 does not distinguish home delivery from counter pickup.
            // SITRA records that choice with each successful EMI operation.
            $detail['package']['delivery_mode'] = $operations->deliveryModesForCodes([$code])[$code] ?? null;
            $policy = app(IpsStagePolicy::class);
            $office = isset($filters['office_cd']) ? (int) $filters['office_cd'] : null;
            $actions = $office === null ? [] : $policy->actions($detail['package'], $office);
            $detail['package']['allowed_actions'] = $actions;
            if ($office !== null && $policy->requiresBolivianDestinationConfirmation($detail['package'], $office)) {
                $detail['package']['bolivian_destination_confirmation_required'] = true;
            }
            if ($office !== null && (array_intersect($actions, ['CUSTOMS_INFO', 'CUSTOMS_HOLD', 'CUSTOMS_RETURN']) === []
                || (int) ($detail['package']['retention_reason_cd'] ?? 0) === IpsStagePolicy::CUSTOMS_HOLD_REASON)) {
                $crossOfficeAction = $policy->crossOfficeCustomsReceiptAction($detail['package'], $office);
                if ($crossOfficeAction !== null) {
                    $detail['package']['cross_office_customs_receipt_action'] = $crossOfficeAction;
                }
            }
            if (in_array('EMR', $detail['package']['allowed_actions'], true) && isset($filters['office_cd'])) {
                $detail['package']['exchange_receptacles'] = $ips->openInboundReceptacles((int) $filters['office_cd']);
            }
            return ['data' => $detail];
        });
    }

    public function showReceptacle(Request $request, string $codigo, IpsRepository $ips)
    {
        $filters = $request->validate(['office_cd' => ['required', 'integer', 'min:0', 'max:32767']]);

        return $this->respond(fn () => ['data' => $ips->receptacleDetail(strtoupper($codigo), (int) $filters['office_cd'])]);
    }

    public function pendingReceptacleOpenings(Request $request, IpsRepository $ips)
    {
        $filters = $request->validate([
            'office_cd' => ['required', 'integer', 'min:1', 'max:32767'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->respond(fn () => $ips->pendingReceptacleOpenings(
            (int) $filters['office_cd'],
            (int) ($filters['page'] ?? 1),
            (int) ($filters['per_page'] ?? 25),
        ));
    }

    public function expectedInboundReceptacles(Request $request, IpsRepository $ips)
    {
        $filters = $request->validate([
            'office_cd' => ['required', 'integer', 'min:1', 'max:32767'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->respond(fn () => $ips->expectedInboundReceptacles(
            (int) $filters['office_cd'],
            (int) ($filters['page'] ?? 1),
            (int) ($filters['per_page'] ?? 25),
        ));
    }

    public function openedReceptaclesForPackageRegistration(Request $request, IpsRepository $ips)
    {
        $filters = $request->validate([
            'office_cd' => ['required', 'integer', 'min:1', 'max:32767'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->respond(fn () => $ips->openedReceptaclesForPackageRegistration(
            (int) $filters['office_cd'],
            (int) ($filters['page'] ?? 1),
            (int) ($filters['per_page'] ?? 25),
        ));
    }

    public function catalog(Request $request, IpsRepository $ips)
    {
        $filters = $request->validate([
            'office_cd' => ['nullable', 'integer', 'min:0', 'max:32767'],
            'customs_return_receptacle_pid' => ['nullable', 'uuid'],
        ]);

        return $this->respond(fn () => ['data' => $ips->catalog(
            isset($filters['office_cd']) ? (int) $filters['office_cd'] : null,
            $filters['customs_return_receptacle_pid'] ?? null,
        )]);
    }

    public function deliveryCatalog(Request $request, IpsRepository $ips)
    {
        $filters = $request->validate(['office_cd' => ['required', 'integer', 'min:0', 'max:32767']]);

        return $this->respond(fn () => ['data' => $ips->deliveryCatalog((int) $filters['office_cd'])]);
    }

    public function users(Request $request, IpsRepository $ips)
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->respond(fn () => $ips->users($filters));
    }

    public function user(int $pid, IpsRepository $ips)
    {
        return $this->respond(fn () => ['data' => $ips->user($pid)]);
    }

    public function createUser(Request $request, IpsRepository $ips)
    {
        $data = $request->validate([
            'user_fid' => ['required', 'string', 'max:256', 'regex:/^[A-Za-z0-9._-]+$/'],
            'user_name' => ['required', 'string', 'max:256'],
            'user_domain' => ['nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9._-]+$/'],
            'office_cd' => ['nullable', 'integer', 'min:0', 'max:32767'],
            'email' => ['nullable', 'email', 'max:256'],
        ]);

        return $this->respond(fn () => ['data' => $ips->createUser($data)], 201);
    }

    public function operation(Request $request, string $id, IpsOperationService $operations)
    {
        return $this->respond(fn () => ['data' => $operations->find($request->user()->id, $id)]);
    }

    public function write(IpsWriteRequest $request, IpsOperationService $operations)
    {
        try {
            $result = $operations->submit($request->user()->id, $request->route()->defaults['ips_action'] ?? 'event', $request->validated());

            return response()->json($result['body'], $result['status'])->header('Idempotency-Replayed', $result['replayed'] ? 'true' : 'false');
        } catch (IpsOperationException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        } catch (Throwable $e) {
            Log::error('IPS API unavailable', ['exception_type' => $e::class]);

            return response()->json(['message' => 'Servicio no disponible. Consulte el estado antes de reenviar una operación.'], 503);
        }
    }

    private function respond(callable $callback, int $status = 200)
    {
        try {
            return response()->json($callback(), $status)->header('Cache-Control', 'no-store');
        } catch (IpsOperationException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        } catch (Throwable $e) {
            Log::error('IPS query unavailable', ['exception_type' => $e::class]);

            return response()->json(['message' => 'No se pudo consultar IPS. Intente nuevamente.'], 503);
        }
    }
}
