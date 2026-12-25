@php
    $money = fn ($v) => config('clinic.currency_symbol').' '.number_format((float) $v, config('clinic.decimal_precision'));
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Orden de compra {{ $order->po_number }}</title>
</head>
<body style="font-family: Arial, Helvetica, sans-serif; color: #1f2937; font-size: 14px;">
    <div style="max-width: 640px; margin: 0 auto; border: 1px solid #e5e7eb; border-radius: 8px; padding: 24px;">
        <div style="text-align: center; border-bottom: 2px solid #0d9488; padding-bottom: 12px;">
            <div style="font-size: 18px; font-weight: bold;">{{ $order->company?->name }}</div>
            <div style="font-size: 13px; color: #6b7280;">ORDEN DE COMPRA <span style="font-family: monospace;">{{ $order->po_number }}</span></div>
        </div>

        {{-- A1.8 — the configured po.email body, when one exists --}}
        @if(!empty($intro))
            <p style="margin-top: 12px; font-size: 13px; white-space: pre-line;">{{ $intro }}</p>
        @endif

        <table style="width: 100%; margin-top: 16px; font-size: 13px;">
            <tr>
                <td style="vertical-align: top; width: 50%;">
                    <strong>Proveedor</strong><br>
                    {{ $order->supplier?->name }}<br>
                    @if($order->supplier?->contact_person) {{ $order->supplier->contact_person }}<br> @endif
                    @if($order->supplier?->phone) Tel: {{ $order->supplier->phone }}<br> @endif
                </td>
                <td style="vertical-align: top; width: 50%; text-align: right;">
                    <strong>Fecha:</strong> {{ $order->created_at?->format('d/m/Y') }}<br>
                    @if($order->expected_on) <strong>Entrega esperada:</strong> {{ $order->expected_on->format('d/m/Y') }}<br> @endif
                    <strong>Almacén destino:</strong> {{ $order->store?->name }}
                </td>
            </tr>
        </table>

        <table style="width: 100%; margin-top: 16px; border-collapse: collapse; font-size: 13px;">
            <thead>
                <tr style="border-bottom: 1px solid #9ca3af; text-align: left;">
                    <th style="padding: 6px 4px;">Ítem</th>
                    <th style="padding: 6px 4px; text-align: right;">Cantidad</th>
                    <th style="padding: 6px 4px; text-align: right;">Precio unit.</th>
                    <th style="padding: 6px 4px; text-align: right;">Total</th>
                </tr>
            </thead>
            <tbody>
                @foreach($order->items as $item)
                    <tr style="border-bottom: 1px solid #e5e7eb;">
                        <td style="padding: 6px 4px;">{{ $item->drug?->label() }}</td>
                        <td style="padding: 6px 4px; text-align: right;">{{ rtrim(rtrim(number_format((float) $item->quantity, 3), '0'), '.') }}</td>
                        <td style="padding: 6px 4px; text-align: right;">{{ $money($item->unit_price) }}</td>
                        <td style="padding: 6px 4px; text-align: right;">{{ $money($item->line_total) }}</td>
                    </tr>
                @endforeach
                <tr>
                    <td colspan="3" style="padding: 8px 4px; text-align: right; font-weight: bold;">TOTAL</td>
                    <td style="padding: 8px 4px; text-align: right; font-weight: bold;">{{ $money($order->total) }}</td>
                </tr>
            </tbody>
        </table>

        @if($note)
            <p style="margin-top: 16px; font-size: 13px;"><strong>Nota:</strong> {{ $note }}</p>
        @endif
        @if($order->note)
            <p style="margin-top: 8px; font-size: 13px;"><strong>Observaciones:</strong> {{ $order->note }}</p>
        @endif

        <p style="margin-top: 24px; font-size: 11px; color: #9ca3af; text-align: center;">
            Emitido por {{ $order->company?->name }} · {{ $order->po_number }}
        </p>
    </div>
</body>
</html>
