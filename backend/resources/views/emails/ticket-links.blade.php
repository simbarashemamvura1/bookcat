<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Your ticket links</title>
</head>
<body style="margin:0;padding:0;background:#f4f4f5;font-family:Arial,Helvetica,sans-serif;color:#18181b;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f4f5;padding:24px 12px;">
    <tr>
        <td align="center">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;">
                <tr>
                    <td style="padding:0 0 16px 0;font-size:20px;font-weight:bold;">Bookcat</td>
                </tr>
                <tr>
                    <td style="background:#ffffff;border-radius:8px;padding:24px;">
                        <h1 style="margin:0 0 8px 0;font-size:22px;">Your tickets</h1>
                        <p style="margin:0;font-size:15px;line-height:22px;">
                            Someone asked for the links to the tickets booked with this email address. Open a link to see the ticket and its QR code.
                        </p>
                    </td>
                </tr>

                @foreach($groups as $group)
                    <tr><td style="height:12px;"></td></tr>
                    <tr>
                        <td style="background:#ffffff;border-radius:8px;padding:20px;">
                            <p style="margin:0;font-size:18px;font-weight:bold;">{{ $group['title'] }}</p>
                            @if($group['when'])<p style="margin:2px 0 0 0;font-size:15px;">{{ $group['when'] }}</p>@endif
                            @if($group['venueName'])<p style="margin:0;font-size:15px;">{{ $group['venueName'] }}</p>@endif

                            @foreach($group['tickets'] as $ticket)
                                <p style="margin:14px 0 0 0;font-size:15px;line-height:21px;">
                                    <strong>{{ $ticket['name'] }}</strong><br>
                                    <span style="font-size:14px;color:#52525b;">{{ $ticket['seat'] }}</span><br>
                                    <a href="{{ $ticket['url'] }}" style="color:#2563eb;">Open this ticket</a>
                                </p>
                            @endforeach
                        </td>
                    </tr>
                @endforeach

                <tr>
                    <td style="padding:16px 4px 0 4px;font-size:12px;line-height:18px;color:#71717a;">
                        If you did not ask for this email, you can ignore it. Anyone with a link can use that ticket, so do not share these links publicly.
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>
</body>
</html>