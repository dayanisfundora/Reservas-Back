<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Casa;
use App\Models\Empresa;
use App\Models\Habitacion;
use App\Models\Reserva;
use App\Models\User;
use App\Support\CurrentEmpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ReservaMoverTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private User $user;
    private Casa $casa;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['gestionar_reservas', 'ver_reservas', 'gestionar_habitaciones', 'ver_habitaciones', 'gestionar_casas'] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'sanctum']);
        }

        $admin = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'sanctum']);
        $admin->syncPermissions(Permission::all());

        $this->empresa = Empresa::query()->create(['nombre' => 'Hostal Test', 'activo' => true]);
        $this->user = User::query()->create(['name' => 'Admin', 'username' => 'admin', 'email' => 'admin@test.local', 'password' => Hash::make('password'), 'is_active' => true]);
        $this->user->assignRole('admin');
        $this->user->empresas()->syncWithoutDetaching([$this->empresa->id]);
        Sanctum::actingAs($this->user);
        CurrentEmpresa::set($this->empresa->id);

        $this->casa = Casa::query()->create(['empresa_id' => $this->empresa->id, 'nombre' => 'Casa Test', 'activo' => true]);
    }

    /** @return array<string, int> */
    private function camas(int $matrimonial = 0, int $twin = 0, int $single = 0): array
    {
        return [
            'matrimonial' => $matrimonial,
            'twin' => $twin,
            'single' => $single,
        ];
    }

    private function room(string $nombre): Habitacion
    {
        return Habitacion::query()->create([
            'empresa_id' => $this->empresa->id,
            'casa_id' => $this->casa->id,
            'nombre' => $nombre,
            'tipo' => Habitacion::TIPO_PRIVADA,
            'capacidad' => 2,
            'activo' => true,
        ]);
    }

    private function reservaBase(Habitacion $habitacion, string $entrada, string $salida): Reserva
    {
        $noches = (int) (new \DateTime($entrada))->diff(new \DateTime($salida))->days;

        return Reserva::query()->create([
            'empresa_id' => $this->empresa->id,
            'casa_id' => $this->casa->id,
            'habitacion_id' => $habitacion->id,
            'cliente_nombre' => 'Hans Henrich Holdinghausen',
            'genero' => Reserva::GENERO_MASCULINO,
            'generos' => [Reserva::GENERO_MASCULINO],
            'agencia' => 'Agencia X',
            'camas' => $this->camas(single: 1),
            'cantidad_personas' => 1,
            'cantidad_noches' => $noches,
            'fecha_entrada' => $entrada,
            'fecha_salida' => $salida,
            'estado' => Reserva::ESTADO_CONFIRMADA,
        ]);
    }

    #[Test]
    public function moving_all_nights_updates_the_same_reservation(): void
    {
        $origen = $this->room('Origen');
        $destino = $this->room('Destino');
        $reserva = $this->reservaBase($origen, '2026-12-20', '2026-12-23');

        $this->postJson("/api/reservas/{$reserva->id}/mover", [
            'habitacion_id' => $destino->id,
            'fecha_desde' => '2026-12-20',
            'fecha_hasta' => '2026-12-22',
        ])->assertOk()
            ->assertJsonPath('data.habitacion_id', $destino->id)
            ->assertJsonPath('data.cantidad_noches', 3);

        $this->assertSame(1, Reserva::query()->count());
        $this->assertSame($destino->id, $reserva->fresh()->habitacion_id);
        $this->assertSame('2026-12-20', $reserva->fresh()->fecha_entrada->format('Y-m-d'));
        $this->assertSame('2026-12-23', $reserva->fresh()->fecha_salida->format('Y-m-d'));
    }

    #[Test]
    public function moving_first_night_splits_into_two_records(): void
    {
        $origen = $this->room('Origen');
        $destino = $this->room('Destino');
        $reserva = $this->reservaBase($origen, '2026-12-20', '2026-12-23');

        $this->postJson("/api/reservas/{$reserva->id}/mover", [
            'habitacion_id' => $destino->id,
            'fecha_desde' => '2026-12-20',
            'fecha_hasta' => '2026-12-20',
        ])->assertOk()
            ->assertJsonPath('data.habitacion_id', $destino->id)
            ->assertJsonPath('data.cantidad_noches', 1);

        $this->assertSame(2, Reserva::query()->count());

        $resto = Reserva::query()->where('habitacion_id', $origen->id)->firstOrFail();
        $this->assertSame('2026-12-21', $resto->fecha_entrada->format('Y-m-d'));
        $this->assertSame('2026-12-23', $resto->fecha_salida->format('Y-m-d'));
        $this->assertSame(2, $resto->cantidad_noches);
        $this->assertSame('Hans Henrich Holdinghausen', $resto->cliente_nombre);
    }

    #[Test]
    public function moving_middle_night_splits_into_three_records(): void
    {
        $origen = $this->room('Origen');
        $destino = $this->room('Destino');
        $reserva = $this->reservaBase($origen, '2026-12-20', '2026-12-26');

        $this->postJson("/api/reservas/{$reserva->id}/mover", [
            'habitacion_id' => $destino->id,
            'fecha_desde' => '2026-12-22',
            'fecha_hasta' => '2026-12-23',
        ])->assertOk();

        $this->assertSame(3, Reserva::query()->count());

        $antes = Reserva::query()->where('id', $reserva->id)->firstOrFail();
        $this->assertSame($origen->id, $antes->habitacion_id);
        $this->assertSame('2026-12-22', $antes->fecha_salida->format('Y-m-d'));
        $this->assertSame(2, $antes->cantidad_noches);

        $movida = Reserva::query()->where('habitacion_id', $destino->id)->firstOrFail();
        $this->assertSame('2026-12-22', $movida->fecha_entrada->format('Y-m-d'));
        $this->assertSame('2026-12-24', $movida->fecha_salida->format('Y-m-d'));
        $this->assertSame(2, $movida->cantidad_noches);
        $this->assertSame($this->casa->id, $movida->casa_id);

        $despues = Reserva::query()
            ->where('habitacion_id', $origen->id)
            ->where('id', '!=', $reserva->id)
            ->firstOrFail();
        $this->assertSame('2026-12-24', $despues->fecha_entrada->format('Y-m-d'));
        $this->assertSame('2026-12-26', $despues->fecha_salida->format('Y-m-d'));
        $this->assertSame(2, $despues->cantidad_noches);

        foreach ([$antes, $movida, $despues] as $tramo) {
            $this->assertSame('Hans Henrich Holdinghausen', $tramo->cliente_nombre);
            $this->assertSame('Agencia X', $tramo->agencia);
        }
    }

    #[Test]
    public function rejects_move_when_target_room_is_busy(): void
    {
        $origen = $this->room('Origen');
        $destino = $this->room('Destino');
        $reserva = $this->reservaBase($origen, '2026-12-20', '2026-12-23');

        $this->reservaBase($destino, '2026-12-21', '2026-12-22');

        $this->postJson("/api/reservas/{$reserva->id}/mover", [
            'habitacion_id' => $destino->id,
            'fecha_desde' => '2026-12-20',
            'fecha_hasta' => '2026-12-22',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['disponibilidad']);

        $this->assertSame(2, Reserva::query()->count());
        $this->assertSame($origen->id, $reserva->fresh()->habitacion_id);
        $this->assertSame('2026-12-23', $reserva->fresh()->fecha_salida->format('Y-m-d'));
    }

    #[Test]
    public function rejects_nights_outside_the_stay(): void
    {
        $origen = $this->room('Origen');
        $destino = $this->room('Destino');
        $reserva = $this->reservaBase($origen, '2026-12-20', '2026-12-23');

        $this->postJson("/api/reservas/{$reserva->id}/mover", [
            'habitacion_id' => $destino->id,
            'fecha_desde' => '2026-12-23',
            'fecha_hasta' => '2026-12-24',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['fecha_desde']);

        $this->assertSame(1, Reserva::query()->count());
    }

    #[Test]
    public function rejects_same_room_and_same_dates(): void
    {
        $origen = $this->room('Origen');
        $reserva = $this->reservaBase($origen, '2026-12-20', '2026-12-23');

        $this->postJson("/api/reservas/{$reserva->id}/mover", [
            'habitacion_id' => $origen->id,
            'fecha_desde' => '2026-12-20',
            'fecha_hasta' => '2026-12-20',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['habitacion_id']);
    }

    #[Test]
    public function moving_days_within_same_room_updates_dates(): void
    {
        $origen = $this->room('Origen');
        $reserva = $this->reservaBase($origen, '2026-12-20', '2026-12-23');

        $this->postJson("/api/reservas/{$reserva->id}/mover", [
            'habitacion_id' => $origen->id,
            'fecha_desde' => '2026-12-20',
            'fecha_hasta' => '2026-12-22',
            'nueva_fecha_entrada' => '2026-12-22',
        ])->assertOk()
            ->assertJsonPath('data.habitacion_id', $origen->id)
            ->assertJsonPath('data.fecha_entrada', '2026-12-22')
            ->assertJsonPath('data.fecha_salida', '2026-12-25')
            ->assertJsonPath('data.cantidad_noches', 3);

        $this->assertSame(1, Reserva::query()->count());
    }

    #[Test]
    public function moving_single_night_within_same_room_rejects_overlap_with_remaining_nights(): void
    {
        $origen = $this->room('Origen');
        $reserva = $this->reservaBase($origen, '2026-12-20', '2026-12-23');

        $this->postJson("/api/reservas/{$reserva->id}/mover", [
            'habitacion_id' => $origen->id,
            'fecha_desde' => '2026-12-20',
            'fecha_hasta' => '2026-12-20',
            'nueva_fecha_entrada' => '2026-12-21',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['disponibilidad']);

        $this->assertSame(1, Reserva::query()->count());
    }
}
