<?php

namespace App\Support;

use App\Enums\OrganizationType;
use App\Enums\PermissionName;

/**
 * Modèle d'arborescence de l'Explorateur documentaire (décisions X1, X2, X5, X7 du 29/11/2026).
 *
 * Chaque nœud : clé courte, code à deux chiffres, nom, visibilité « client » (portail à venir,
 * enregistrée sans être affichée) et permission requise pour un dossier à accès restreint.
 * La clé de modèle d'un dossier est le chemin des clés (« perm/rel/kyc », « ex/pc/ach », « cab/rh »).
 */
final class DocumentTree
{
    /** Niveaux de dossiers sous le dossier client (EX_2026 / Pièces / Banques / Compte SGBCI). */
    public const CLIENT_MAX_LEVEL = 4;

    /** Niveaux dans l'Espace Cabinet (rubrique + 2). */
    public const CABINET_MAX_LEVEL = 3;

    public const INBOX = 'inbox';

    public const PERMANENT = 'perm';

    public const EXERCISE = 'ex';

    public const INBOX_NAME = 'À classer';

    public const PERMANENT_NAME = '00_PERMANENT';

    /**
     * Dossier permanent d'un client.
     *
     * @return list<array<string, mixed>>
     */
    public static function permanent(): array
    {
        return [
            self::node('jur', '01', 'Juridique', true),
            self::node('fis', '02', 'Fiscal', true),
            self::node('soc', '03', 'Social', true),
            self::node('cpt', '04', 'Comptable', false),
            self::node('bq', '05', 'Banques', true),
            self::node('rel', '06', 'Relation cabinet', true, null, [
                self::node('lm', '01', 'Lettre de mission', true),
                self::node('kyc', '02', 'KYC / LBC-FT', false, PermissionName::SpaceKyc),
                self::node('hon', '03', 'Honoraires', true),
                self::node('cor', '04', 'Correspondances', false),
            ]),
        ];
    }

    /**
     * Rubriques d'un exercice (dossier EX_AAAA).
     *
     * @return list<array<string, mixed>>
     */
    public static function exercise(): array
    {
        return [
            self::node('pc', '01', 'Pièces comptables', true, null, [
                self::node('ach', '01', 'Achats', true),
                self::node('vte', '02', 'Ventes', true),
                self::node('bq', '03', 'Banques', true),
                self::node('cai', '04', 'Caisse', true),
                self::node('ndf', '05', 'Notes de frais', true),
                self::node('aut', '06', 'Autres pièces', true),
            ]),
            self::node('fx', '02', 'Fiscal', true, null, [
                self::node('tva', '01', 'TVA', true),
                self::node('ret', '02', 'Retenues et impôts sur salaires', true),
                self::node('aco', '03', 'Acomptes, patente, foncier', true),
                self::node('dsf', '04', 'DSF / liasse fiscale', true),
                self::node('avi', '05', 'Avis, contrôles, contentieux', true),
            ]),
            self::node('sx', '03', 'Social', true, null, [
                self::node('bp', '01', 'Bulletins de paie', true),
                self::node('cn', '02', 'Déclarations CNPS', true),
                self::node('da', '03', 'Déclarations annuelles', true),
                self::node('es', '04', 'Entrées / sorties', true),
            ]),
            self::node('tc', '04', 'Travaux cabinet', false, null, [
                self::node('bal', '01', 'Balances et grands livres', false),
                self::node('rap', '02', 'Rapprochements bancaires', false),
                self::node('rev', '03', 'Révision par cycle', false),
                self::node('syn', '04', 'Note de synthèse', false),
            ]),
            self::node('ef', '05', 'États financiers', true),
            self::node('ec', '06', 'Échanges', true),
        ];
    }

    /**
     * Rubriques de l'Espace Cabinet.
     *
     * @return list<array<string, mixed>>
     */
    public static function cabinet(): array
    {
        return [
            self::node('dir', '01', 'Direction', false, PermissionName::SpaceDirection),
            self::node('rh', '02', 'Ressources humaines', false, PermissionName::SpaceHr),
            self::node('fin', '03', 'Finance cabinet', false),
            self::node('qua', '04', 'Qualité et conformité', false),
            self::node('mod', '05', 'Modèles', false),
            self::node('doc', '06', 'Documentation', false),
            self::node('com', '07', 'Commercial', false),
            self::node('arc', '08', 'Archives clients', false, PermissionName::SpaceArchives),
            self::node(self::SHARED, '09', self::SHARED_NAME, false),
        ];
    }

    /** Clé de la rubrique qui regroupe un dossier par service (entreprise). */
    public const SERVICES = 'srv';

    /** Rubrique « Partagés avec tous » (07/12/2026, série 2, point 9). */
    public const SHARED = 'shr';

    public const SHARED_NAME = 'Partagés avec tous';

    /** Niveaux d'accès d'une rubrique interne (07/12/2026). */
    public const ACCESS_ALL = 'tous';

    public const ACCESS_RESTRICTED = 'restreint';

    /**
     * Rubriques du modèle ouvertes à tous les membres ; les autres sont restreintes à la Direction,
     * à l'Administrateur, au Responsable GED et aux comptes habilités (modifiable par rubrique).
     */
    public const OPEN_RUBRICS = ['mod', 'doc', self::SHARED, self::SERVICES];

    public static function defaultAccessLevel(string $rubricKey): string
    {
        return in_array($rubricKey, self::OPEN_RUBRICS, true) ? self::ACCESS_ALL : self::ACCESS_RESTRICTED;
    }

    /**
     * Rubriques de l'Espace Entreprise (organisation de type « entreprise », 02/12/2026). La rubrique
     * « Services » reçoit automatiquement un dossier par service (département) de l'entreprise.
     *
     * @return list<array<string, mixed>>
     */
    public static function entreprise(): array
    {
        return [
            self::node('dir', '01', 'Direction générale', false, PermissionName::SpaceDirection),
            self::node('adm', '02', 'Administratif', false),
            self::node('fin', '03', 'Finances et comptabilité', false),
            self::node('jur', '04', 'Juridique', false),
            self::node('com', '05', 'Commercial', false),
            self::node('rh', '06', 'Ressources humaines', false, PermissionName::SpaceHr),
            self::node('ctr', '07', 'Contrats', false),
            self::node('qua', '08', 'Qualité et conformité', false),
            self::node('mod', '09', 'Modèles', false),
            self::node(self::SERVICES, '10', 'Services', false),
            self::node(self::SHARED, '11', self::SHARED_NAME, false),
        ];
    }

    /**
     * Rubriques de l'espace interne selon la nature de l'organisation.
     *
     * @return list<array<string, mixed>>
     */
    public static function internal(OrganizationType $type): array
    {
        return $type === OrganizationType::Entreprise ? self::entreprise() : self::cabinet();
    }

    /**
     * Rubriques de rangement possibles pour un type de document (Paramètres, création d'un type) :
     * clé du modèle, libellé lisible et espace.
     *
     * @return list<array{key: string, label: string, space: string}>
     */
    public static function targets(?OrganizationType $type = null): array
    {
        $type ??= OrganizationType::Cabinet;
        $targets = $type === OrganizationType::Cabinet ? [['key' => self::INBOX, 'label' => self::INBOX_NAME, 'space' => 'client']] : [];
        $walk = function (array $nodes, string $prefix, string $label, string $space) use (&$walk, &$targets): void {
            foreach ($nodes as $node) {
                $key = $prefix.'/'.$node['key'];
                $text = $label.' › '.$node['code'].' '.$node['name'];
                $targets[] = ['key' => $key, 'label' => $text, 'space' => $space];
                $walk($node['children'], $key, $text, $space);
            }
        };
        if ($type === OrganizationType::Cabinet) {
            $walk(self::permanent(), self::PERMANENT, self::PERMANENT_NAME, 'client');
            $walk(self::exercise(), self::EXERCISE, 'EX_AAAA', 'client');
        }
        $walk(self::internal($type), 'cab', $type->internalSpaceLabel(), 'cabinet');

        return $targets;
    }

    public static function exerciseName(int $year): string
    {
        return 'EX_'.$year;
    }

    /**
     * @param  list<array<string, mixed>>  $children
     * @return array<string, mixed>
     */
    private static function node(string $key, string $code, string $name, bool $client, ?PermissionName $permission = null, array $children = []): array
    {
        return [
            'key' => $key,
            'code' => $code,
            'name' => $name,
            'client_visible' => $client,
            'permission' => $permission?->value,
            'children' => $children,
        ];
    }
}
