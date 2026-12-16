<!doctype html>
<html lang="hr">
<head><meta charset="utf-8"></head>
<body style="font-family: -apple-system, Arial, sans-serif; background:#f4f5f7; margin:0; padding:24px;">
    <table role="presentation" width="100%" style="max-width:480px;margin:0 auto;background:#fff;border-radius:10px;overflow:hidden;border:1px solid #e3e5ea;">
        <tr>
            <td style="padding:24px;">
                <h1 style="font-size:1.2rem;margin:0 0 4px;">Hvala na kupnji!</h1>
                <p style="color:#6b7280;margin:0 0 20px;">Narudžba #{{ $order->id }} — {{ $event->name }}</p>

                @foreach ($tickets as $ticket)
                    <div style="border:1px solid #e3e5ea;border-radius:8px;padding:16px;margin-bottom:12px;text-align:center;">
                        <div style="font-weight:600;margin-bottom:8px;">{{ $event->name }}</div>
                        <img src="{{ url("/tickets/{$ticket->code}/barcode") }}" alt="Barkod {{ $ticket->code }}" style="max-width:100%;height:60px;">
                        <div style="font-family:monospace;font-size:0.85rem;letter-spacing:1px;margin-top:8px;color:#1c1f26;">{{ $ticket->code }}</div>
                    </div>
                @endforeach

                <p style="color:#6b7280;font-size:0.85rem;margin-top:20px;">
                    Pokažite ovaj barkod (ispisan ili na ekranu) na ulazu - svaka ulaznica
                    vrijedi za jedan ulazak.
                </p>
                <p style="color:#9ca3af;font-size:0.78rem;margin-top:24px;">Fer Projekti d.o.o. — demo prodaja ulaznica</p>
            </td>
        </tr>
    </table>
</body>
</html>
