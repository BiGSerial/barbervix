<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Agenda\BookAppointment;
use App\Domain\Access\Permission;
use App\Domain\Agenda\AgendaAccess;
use App\Http\Controllers\Controller;
use App\Http\Requests\AppointmentRequest;
use App\Http\Requests\CancelAppointmentRequest;
use App\Http\Resources\AppointmentResource;
use App\Models\Appointment;
use App\Models\User;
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

    /** Fora do que a pessoa pode ver = não encontrado (não revela existência). */
    private function find(string $id): Appointment
    {
        $appointment = Appointment::query()->with(['unit', 'professional', 'client', 'items'])->find($id);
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
