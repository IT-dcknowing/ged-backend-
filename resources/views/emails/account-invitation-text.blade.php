{!! $reset ? 'Votre nouveau mot de passe temporaire' : 'Bienvenue sur la '.$platform !!}

Bonjour {!! $name !!},

@if ($reset)
Un administrateur vous a renvoyé une invitation pour votre compte {!! $platform !!}. L'ancien mot de passe ne fonctionne plus : utilisez celui ci-dessous.
@else
Un compte vient d'être créé pour vous sur la {!! $platform !!}. Voici vos identifiants pour vous connecter.
@endif

Identifiant (adresse e-mail) : {!! $email !!}
Mot de passe {!! $mustChange ? 'temporaire ' : '' !!}: {!! $password !!}
@if ($expires)
Valable jusqu'au {!! $expires !!}.
@endif

Se connecter : {!! $loginUrl !!}

Première connexion :
1. Ouvrez la page de connexion de la GED.
2. Saisissez votre adresse e-mail : {!! $email !!}.
3. Copiez et collez le mot de passe temporaire ci-dessus.
@if ($mustChange)
4. Choisissez votre propre mot de passe, puis confirmez-le : 8 caractères au moins, avec une majuscule, une minuscule et un chiffre.
5. Vous accédez ensuite à votre espace habituel.
@else
4. Vous pourrez modifier ce mot de passe à tout moment depuis votre profil.
@endif

Ne communiquez jamais ce mot de passe : personne de la GED ne vous le demandera.@if ($expires) Passé ce délai, demandez à l'administrateur de vous renvoyer une invitation.@endif Si vous n'attendiez pas ce message, prévenez l'administrateur de la GED.

{!! $platform !!}
@foreach ($identity as $line)
{!! $line !!}
@endforeach
