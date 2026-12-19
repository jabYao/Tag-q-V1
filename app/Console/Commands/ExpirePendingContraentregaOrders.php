<?php

namespace App\Console\Commands;

use App\Services\OrderCancellationService;
use Illuminate\Console\Command;

/**
 * Cierre de pedidos contraentrega abandonados.
 *
 * Un pedido contraentrega descuenta el stock desde el checkout. Si el cliente
 * nunca confirma el abono, el pedido queda en `pendiente_de_pago` y bloquea el
 * inventario hasta que un admin lo cancele a mano. Este comando cancela los que
 * llevan más de CONTRAENTREGA_PENDING_TTL_HOURS (default 48) sin abono
 * confirmado y libera su stock.
 *
 * Solo afecta `payment_method = contraentrega` + `status = pendiente_de_pago` +
 * abono de envío pendiente (`shipping_cost > 0`) + `advance_confirmed_at IS
 * NULL`: Wompi tiene su propia TTL, un abono confirmado protege el pedido y un
 * pedido con envío gratis no tiene abono que confirmar. La cancelación es
 * transaccional e idempotente, así que repetir la ejecución no duplica stock.
 *
 * Se programa cada hora en `routes/console.php` y es seguro ejecutarlo a mano.
 * No hace llamadas de red.
 */
class ExpirePendingContraentregaOrders extends Command
{
    protected $signature = 'orders:expire-contraentrega-pending';

    protected $description = 'Cancela los pedidos contraentrega abandonados y libera su stock reservado';

    public function handle(OrderCancellationService $cancellations): int
    {
        $ttlHours = $cancellations->contraentregaTtlHours();
        $expired = $cancellations->expireContraentregaPending();

        $this->info(sprintf(
            'Pedidos contraentrega pendientes expirados: %d (TTL %d horas).',
            $expired,
            $ttlHours,
        ));

        return self::SUCCESS;
    }
}
