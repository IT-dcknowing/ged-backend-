{{-- Invitation (08/12/2026) : identifiants de connexion envoyés au titulaire du compte. Mise en page en
     tableaux et styles en ligne (lus par toutes les messageries), largeur fluide jusqu'à 600 px. --}}
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <meta name="supported-color-schemes" content="light">
    <title>{{ $platform }}</title>
    <style>
        @media only screen and (max-width: 620px) {
            .gutter { padding-left: 18px !important; padding-right: 18px !important; }
            .card { border-radius: 0 !important; }
            .password { font-size: 19px !important; letter-spacing: 1px !important; }
            .button a { display: block !important; }
        }
    </style>
</head>
<body style="margin:0; padding:0; background-color:#f4f1e8; -webkit-text-size-adjust:100%;">
<div style="display:none; max-height:0; overflow:hidden; opacity:0;">
    {{ $reset ? 'Votre nouveau mot de passe temporaire pour la '.$platform.'.' : 'Votre compte '.$platform.' est prêt : voici vos identifiants de connexion.' }}
</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#f4f1e8;">
    <tr>
        <td align="center" style="padding:28px 0;">
            <table role="presentation" class="card" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:600px; background-color:#ffffff; border:1px solid #e7dcc0; border-radius:14px; overflow:hidden; font-family:Arial, Helvetica, sans-serif; color:#26231c;">
                {{-- En-tête : logo de l'organisation, sinon le logo officiel de la GED. --}}
                <tr>
                    <td class="gutter" style="background-color:#1a1a1a; padding:22px 32px; border-bottom:3px solid #c9a227;">
                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                            <tr>
                                @if ($logo)
                                    <td width="64" valign="middle" style="padding-right:14px;">
                                        <img src="{{ $message->embedData($logo['data'], $logo['name'], $logo['mime']) }}" alt="" width="56" style="display:block; width:56px; max-width:56px; height:auto; background-color:#ffffff; border-radius:8px; padding:4px;">
                                    </td>
                                @elseif ($appLogo)
                                    <td width="64" valign="middle" style="padding-right:14px;">
                                        <img src="{{ $message->embedData($appLogo['data'], $appLogo['name'], $appLogo['mime']) }}" alt="GED" width="56" style="display:block; width:56px; max-width:56px; height:auto; border-radius:12px;">
                                    </td>
                                @endif
                                <td valign="middle" style="font-size:19px; font-weight:bold; color:#e7c65a; letter-spacing:0.3px;">
                                    {{ $platform }}
                                    <div style="font-size:12px; font-weight:normal; color:#d8d2c2; letter-spacing:0; margin-top:3px;">Gestion électronique des documents</div>
                                </td>
                            </tr>
                        </table>
                    </td>
                </tr>

                <tr>
                    <td class="gutter" style="padding:30px 32px 8px 32px;">
                        <h1 style="margin:0 0 14px 0; font-size:21px; line-height:1.3; color:#1a1a1a;">
                            {{ $reset ? 'Votre nouveau mot de passe temporaire' : 'Bienvenue sur la '.$platform }}
                        </h1>
                        <p style="margin:0 0 12px 0; font-size:15px; line-height:1.6;">Bonjour {{ $name }},</p>
                        <p style="margin:0 0 20px 0; font-size:15px; line-height:1.6;">
                            @if ($reset)
                                Un administrateur vous a renvoyé une invitation pour votre compte {{ $platform }}. L'ancien mot de passe ne fonctionne plus : utilisez celui ci-dessous.
                            @else
                                Un compte vient d'être créé pour vous sur la {{ $platform }}. Voici vos identifiants pour vous connecter.
                            @endif
                        </p>
                    </td>
                </tr>

                {{-- Identifiants. --}}
                <tr>
                    <td class="gutter" style="padding:0 32px;">
                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#fbf3da; border:1px solid #e7dcc0; border-left:4px solid #c9a227; border-radius:10px;">
                            <tr>
                                <td style="padding:18px 20px;">
                                    <div style="font-size:11px; font-weight:bold; letter-spacing:1.2px; text-transform:uppercase; color:#9c7a12;">Identifiant (adresse e-mail)</div>
                                    <div style="margin:5px 0 16px 0; font-size:16px; font-weight:bold; color:#1a1a1a; word-break:break-all;">{{ $email }}</div>
                                    <div style="font-size:11px; font-weight:bold; letter-spacing:1.2px; text-transform:uppercase; color:#9c7a12;">Mot de passe {{ $mustChange ? 'temporaire' : '' }}</div>
                                    <div class="password" style="margin:6px 0 0 0; font-family:'Courier New', Courier, monospace; font-size:22px; font-weight:bold; letter-spacing:2px; color:#1a1a1a; word-break:break-all;">{{ $password }}</div>
                                    @if ($expires)
                                        <div style="margin-top:12px; font-size:13px; color:#5f5949;">Valable jusqu'au <strong style="color:#1a1a1a;">{{ $expires }}</strong>.</div>
                                    @endif
                                </td>
                            </tr>
                        </table>
                    </td>
                </tr>

                {{-- Bouton de connexion. --}}
                <tr>
                    <td class="gutter button" align="center" style="padding:26px 32px 6px 32px;">
                        <a href="{{ $loginUrl }}" style="display:inline-block; background-color:#1a1a1a; color:#e7c65a; font-size:15px; font-weight:bold; text-decoration:none; padding:13px 28px; border-radius:9px;">Se connecter à la GED</a>
                        <div style="margin-top:10px; font-size:12px; color:#5f5949; word-break:break-all;">ou ouvrez : <a href="{{ $loginUrl }}" style="color:#9c7a12;">{{ $loginUrl }}</a></div>
                    </td>
                </tr>

                {{-- Première connexion. --}}
                <tr>
                    <td class="gutter" style="padding:22px 32px 4px 32px;">
                        <h2 style="margin:0 0 10px 0; font-size:15px; color:#1a1a1a;">Première connexion</h2>
                        <ol style="margin:0; padding-left:20px; font-size:14px; line-height:1.7;">
                            <li>Ouvrez la page de connexion de la GED.</li>
                            <li>Saisissez votre adresse e-mail : <strong>{{ $email }}</strong>.</li>
                            <li>Copiez et collez le mot de passe temporaire ci-dessus.</li>
                            @if ($mustChange)
                                <li>Choisissez votre propre mot de passe, puis confirmez-le : 8 caractères au moins, avec une majuscule, une minuscule et un chiffre.</li>
                                <li>Vous accédez ensuite à votre espace habituel.</li>
                            @else
                                <li>Vous pourrez modifier ce mot de passe à tout moment depuis votre profil.</li>
                            @endif
                        </ol>
                    </td>
                </tr>

                <tr>
                    <td class="gutter" style="padding:20px 32px 28px 32px;">
                        <p style="margin:0; padding:12px 14px; background-color:#f4f1e8; border-radius:8px; font-size:13px; line-height:1.6; color:#5f5949;">
                            Ne communiquez jamais ce mot de passe : personne de la GED ne vous le demandera.
                            @if ($expires)
                                Passé ce délai, demandez à l'administrateur de vous renvoyer une invitation.
                            @endif
                            Si vous n'attendiez pas ce message, prévenez l'administrateur de la GED.
                        </p>
                    </td>
                </tr>

                {{-- Pied : fiche d'identité de l'organisation. --}}
                <tr>
                    <td class="gutter" style="padding:18px 32px; background-color:#f4f1e8; border-top:1px solid #e7dcc0; font-size:12px; line-height:1.6; color:#5f5949;">
                        <strong style="color:#26231c;">{{ $platform }}</strong>
                        @foreach ($identity as $line)
                            <br>{{ $line }}
                        @endforeach
                    </td>
                </tr>
            </table>
            <div style="max-width:600px; padding:14px 18px 0 18px; font-family:Arial, Helvetica, sans-serif; font-size:11px; color:#8a8370;">
                Message envoyé automatiquement, merci de ne pas y répondre.
            </div>
        </td>
    </tr>
</table>
</body>
</html>
