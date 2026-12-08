<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Agenda\BookAppointment;
use App\Actions\Queue\ManageQueue;
use App\Domain\Access\Permission;
use App\Domain\Agenda\AgendaAccess;
use App\Domain\Queue\CheckInLink;
use App\Domain\Queue\QueueAccess;
use App\Http\Controllers\Controller;
use App\Http\Requests\AppointmentRequest;
use App\Http\Requests\CancelAppointmentRequest;
use App\Http\Resources\AppointmentResource;
use App\Http\Resources\VisitResource;
use App\Models\Appointment;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class AppointmentController extends Controller
{
    public function __construct(
        private readonly BookAppointment $book,
        private readonly AgendaAccess $access,
    ) {}

    public function store(AppointmentRequest $request): JsonResponse
    {
        $this->authorizePermission(Permission::AgendaManage);
        $appointment = $this->book->create($request->validated(), $this->actor($request));

        return (new AppointmentResource($appointment))->response()->setStatusCode($appointment->wasRecentlyCreated ? 201 : 200);
    }

    public function show(string $appointment): AppointmentResource
    {
        return new AppointmentResource($this->find($appointment));
    }

    public function reschedule(AppointmentRequest $request, string $appointment): AppointmentResource
    {
        $this->authorizePermission(Permission::AgendaManage);

        return new AppointmentResource($this->book->reschedule($this->find($appointment), $request->validated()));
    }

    public function cancel(CancelAppointmentRequest $request, string $appointment): AppointmentResource
    {
        $this->authorizePermission(Permission::AgendaManage);

        return new AppointmentResource($this->book->cancel($this->find($appointment), $request->validated(), $this->actor($request)));
    }

    public function checkIn(Request $request, string $appointment, ManageQueue $queue, QueueAccess $access): JsonResponse
    {
        $model = $this->find($appointment);
        if (! $access->canManage($model->unit)) {
            throw new AuthorizationException;
        }
        $data = $request->validate(['display_name' => ['sometimes', 'nullable', 'string', 'max:40']]);
        $visit = $queue->checkIn($model, 'reception', $this->actor($request), null, isset($data['display_name']) ? (string) $data['display_name'] : null);

        return (new VisitResource($visit->load(['unit', 'appointment.items', 'appointment.client', 'client', 'preferredProfessional', 'professional', 'station'])))
            ->response()->setStatusCode($visit->wasRecentlyCreated ? 201 : 200);
    }

    public function noShow(string $appointment, ManageQueue $queue, QueueAccess $access): AppointmentResource
    {
        $model = $this->find($appointment);
        if (! $access->canManage($model->unit)) {
            throw new AuthorizationException;
        }

        return new AppointmentResource($queue->markNoShow($model));
    }

    /** Link assinado para o cliente avisar que chegou (P2). */
    public function checkInLink(string $appointment, QueueAccess $access): JsonResponse
    {
        $model = $this->find($appointment);
        if (! in_array('check_in_link', $access->appointmentActions($model), true)) {
            throw new AuthorizationException('Link indisponível para este agendamento.');
        }

        return response()->json(['data' => [
            'path' => '/c/'.CheckInLink::token($model),
            'has_location' => $model->unit->latitude !== null,
        ]]);
    }

    /** Fora do que a pessoa pode ver = não encontrado (não revela existência). */
    private function find(string $id): Appointment
    {
        $appointment = Appointment::query()->with(['unit', 'professional', 'client', 'items', 'visit'])->find($id);
        if (! $appointment || ! $this->access->canView($appointment)) {
            throw new NotFoundHttpException;
        }

        return $appointment;
    }

    private function actor(Request $request): string
    {
        /** @var User $user */
        $user = $request->user();

        return $user->id;
    }
}
