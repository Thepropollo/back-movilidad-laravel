<?php

namespace Domain\Compensations\Support;

final class PaymentStatus
{
    public const PENDIENTE_COMPROBANTE = 'pendiente_comprobante';
    public const CONFIRMADO_CONDUCTOR = 'confirmado_conductor';
    public const EN_DISPUTA = 'en_disputa';
    public const VERIFICADO_MOVILIDAD = 'verificado_movilidad';
}
