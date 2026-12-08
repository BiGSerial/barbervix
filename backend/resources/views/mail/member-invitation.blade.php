<!DOCTYPE html>
<html lang="pt-BR">
<body style="font-family: Arial, sans-serif; color: #1f2937; line-height: 1.5; max-width: 560px; margin: 0 auto; padding: 24px;">
    <p>Olá, {{ $inviteeName }}!</p>
    <p>A <strong>{{ $organizationName }}</strong> convidou você para a equipe no BarberVix, com o perfil <strong>{{ $roleName }}</strong>.</p>
    <p style="margin: 28px 0;">
        <a href="{{ $link }}" style="background: #111827; color: #ffffff; padding: 12px 20px; border-radius: 10px; text-decoration: none; font-weight: bold;">Ver convite</a>
    </p>
    <p>O convite vale até {{ $expires }}. Se o botão não funcionar, copie este endereço no navegador:<br>{{ $link }}</p>
    <p style="color: #6b7280; font-size: 14px;">Se você não esperava este convite, ignore este e-mail.</p>
    <p style="color: #6b7280; font-size: 12px;">BarberVix · Vixforge Softwares</p>
</body>
</html>
