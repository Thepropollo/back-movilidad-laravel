<?php

namespace Tests\Unit;

use Domain\Solicitudes\Models\MobilizationRequest;
use Domain\Vehicles\Models\Vehicle;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class BloqueosAsignacionTest extends TestCase
{
    public function test_aceite_vencido_por_kilometraje_actual_y_proyectado(): void
    {
        $vehicle = new Vehicle(['current_mileage' => 9000, 'next_oil_change_mileage' => 9000]);

        $this->assertTrue($vehicle->isOilChangeOverdue());
        $this->assertFalse($vehicle->isOilChangeOverdue(8999));
    }

    public function test_vehiculo_bloqueado_lanza_conflicto(): void
    {
        $this->expectException(ConflictHttpException::class);

        (new Vehicle(['current_mileage' => 10000, 'next_oil_change_mileage' => 9000]))->ensureNotOilChangeOverdue();
    }

    public function test_solicitud_sin_declaracion_de_fondos_lanza_conflicto(): void
    {
        $this->expectException(ConflictHttpException::class);

        (new MobilizationRequest(['fund_declaration_accepted_at' => null]))->ensureFundsDeclared();
    }

    public function test_solicitud_con_declaracion_de_fondos_pasa(): void
    {
        (new MobilizationRequest(['fund_declaration_accepted_at' => now()]))->ensureFundsDeclared();

        $this->addToAssertionCount(1);
    }
}
