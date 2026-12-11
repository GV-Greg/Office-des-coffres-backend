<?php

namespace App\Support;

/**
 * La voie par laquelle un compte est supprimé, écrite au journal d'audit. Les valeurs sont celles qu'on lit dans
 * `storage/logs/audit-AAAA-MM-JJ.log`.
 */
enum DeletionPath: string
{
    /** Le joueur supprime son compte depuis le site. */
    case Api = 'api';

    /** Un administrateur le supprime depuis le panneau. */
    case Panel = 'panneau';

    /** Suppression depuis la page de profil web. */
    case Profile = 'profil';

    /** Purge des comptes inactifs ou jamais confirmés. */
    case Purge = 'purge';
}
