<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="light">
    <meta name="supported-color-schemes" content="light">
    <style>
        body, table, td, p, a { -webkit-text-size-adjust: 100%; -ms-text-size-adjust: 100%; }
        body { margin: 0 !important; padding: 0 !important; width: 100% !important; background-color: #f4f6f8; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; color: #1e293b; }
        @media only screen and (max-width: 620px) {
            .email-container { width: 100% !important; border-radius: 0 !important; }
            .email-body { padding: 24px 20px !important; }
            .email-header { padding: 24px 20px !important; }
            .email-footer { padding: 20px !important; }
            .otp-code { font-size: 30px !important; letter-spacing: 6px !important; }
        }
    </style>
</head>
<body style="margin:0;padding:0;background-color:#f4f6f8;">
    <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="background-color:#f4f6f8;">
        <tr>
            <td align="center" style="padding:24px 12px;">
                <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="600" class="email-container" style="max-width:600px;width:100%;background-color:#ffffff;border-radius:10px;overflow:hidden;border:1px solid #e2e8f0;box-shadow:0 2px 8px rgba(15,23,42,0.05);">
                    <!-- Brand Header -->
                    <tr>
                        <td class="email-header" style="background-color:#0f5132;padding:26px 32px;text-align:left;">
                            <p style="margin:0 0 6px 0;font-size:12px;font-weight:700;letter-spacing:1.4px;text-transform:uppercase;color:#fde68a;">
                                Mustafiz Foundation
                            </p>
                            <h1 style="margin:0;font-size:22px;line-height:1.3;font-weight:700;color:#ffffff;">
                                @yield('heading', 'Mustafiz Foundation Job Portal')
                            </h1>
                        </td>
                    </tr>
                    <!-- Gold Accent Bar -->
                    <tr>
                        <td style="height:3px;background-color:#e89e1e;font-size:0;line-height:0;">&nbsp;</td>
                    </tr>
                    <!-- Body -->
                    <tr>
                        <td class="email-body" style="padding:32px;text-align:left;font-size:16px;line-height:1.6;color:#1e293b;">
                            @yield('content')
                        </td>
                    </tr>
                    <!-- Footer -->
                    <tr>
                        <td class="email-footer" style="background-color:#f8fafc;border-top:1px solid #e2e8f0;padding:22px 32px;text-align:left;font-size:12px;line-height:1.6;color:#64748b;">
                            <p style="margin:0 0 6px 0;font-weight:700;color:#0f5132;font-size:13px;">
                                Mustafiz Foundation
                            </p>
                            <p style="margin:0 0 6px 0;line-height:1.6;">
                                74-09 37th Avenue Suite 203B, Jackson Heights, NY 11372
                            </p>
                            <p style="margin:0 0 8px 0;line-height:1.8;">
                                <a href="tel:+18337114030" style="color:#0f5132;text-decoration:none;white-space:nowrap;">1-833-711-4030</a>
                                &nbsp;&nbsp;&bull;&nbsp;&nbsp;
                                <a href="tel:+16465863891" style="color:#0f5132;text-decoration:none;white-space:nowrap;">+1 (646) 586-3891</a>
                                <br>
                                Email us at <a href="mailto:info@mustafiz.org" style="color:#0f5132;text-decoration:none;font-weight:600;">info@mustafiz.org</a>
                            </p>
                            <p style="margin:0 0 6px 0;">
                                <a href="https://mustafiz.org" target="_blank" style="color:#0f5132;text-decoration:underline;">Website</a>
                                &nbsp;&bull;&nbsp;
                                <a href="https://mustafiz.org/privacy-policy" target="_blank" style="color:#0f5132;text-decoration:underline;">Privacy Policy</a>
                                &nbsp;&bull;&nbsp;
                                <a href="https://mustafiz.org/terms" target="_blank" style="color:#0f5132;text-decoration:underline;">Terms of Service</a>
                            </p>
                            <p style="margin:0;color:#94a3b8;font-size:11px;">
                                &copy; {{ date('Y') }} Mustafiz Foundation. All rights reserved.
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
