<?php

namespace App\Services\Organisation;

use App\Enums\OrganizationType;
use App\Models\Company;
use App\Models\DocumentCategory;
use App\Models\DocumentType;
use App\Models\Scopes\CompanyScope;
use App\Support\DocumentTree;

/**
 * Types du dépôt guidé (décision X3 du 29/11/2026, maquette du module documents).
 *
 * Chaque type indique son dossier de rangement par la clé du modèle d'arborescence
 * (App\Support\DocumentTree) : « ex/pc/ach » se range dans l'exercice choisi, « perm/jur » dans le
 * dossier permanent, « inbox » dans « À classer », « cab/fin » dans l'Espace Cabinet.
 * Chaque compagnie reçoit cette liste à sa création. Opération rejouable : un type existant
 * n'est jamais modifié.
 */
class DocumentReferentialService
{
    /**
     * Catégorie (code, 20 caractères au plus) => [libellé, espace, [[code, libellé, dossier, validation, réservé au cabinet], ...]].
     *
     * @var array<string, array{0: string, 1: string, 2: list<array{0: string, 1: string, 2: string, 3: bool, 4: bool}>}>
     */
    public const REFERENTIAL = [
        'PIECES' => ['Pièces comptables', 'client', [
            ['FACT-ACH', 'Facture fournisseur (achat)', 'ex/pc/ach', false, false],
            ['FACT-VTE', 'Facture client (vente)', 'ex/pc/vte', false, false],
            ['REL-BQ', 'Relevé bancaire', 'ex/pc/bq', false, false],
            ['CAISSE', 'Pièce de caisse', 'ex/pc/cai', false, false],
            ['NDF', 'Note de frais', 'ex/pc/ndf', false, false],
            ['PIECE', 'Autre pièce comptable', 'ex/pc/aut', false, false],
        ]],
        'FISCAL' => ['Fiscal', 'client', [
            ['DECL-TVA', 'Déclaration de TVA', 'ex/fx/tva', true, false],
            ['DECL-ITS', 'Retenues / impôts sur salaires', 'ex/fx/ret', true, false],
            ['ACOMPTE', 'Acompte, patente, impôt foncier', 'ex/fx/aco', true, false],
            ['DSF', 'DSF / liasse fiscale', 'ex/fx/dsf', true, false],
            ['AVIS', 'Avis d\'imposition, contrôle fiscal', 'ex/fx/avi', false, false],
        ]],
        'SOCIAL' => ['Social', 'client', [
            ['BULL', 'Bulletin de paie', 'ex/sx/bp', true, false],
            ['DECL-CNPS', 'Déclaration CNPS', 'ex/sx/cn', true, false],
            ['DISA', 'Déclaration annuelle des salaires', 'ex/sx/da', true, false],
            ['RH', 'Contrat, entrée ou sortie de salarié', 'ex/sx/es', false, false],
        ]],
        'CLOTURE' => ['Clôture', 'client', [
            ['EF', 'États financiers', 'ex/ef', true, false],
            ['PV-APP', 'PV d\'approbation des comptes', 'ex/ef', false, false],
            ['ECH', 'Courrier ou échange de l\'exercice', 'ex/ec', true, false],
        ]],
        'TRAVAUX' => ['Travaux cabinet', 'client', [
            ['BAL', 'Balance, grand livre, journaux', 'ex/tc/bal', true, true],
            ['RAPP', 'Rapprochement bancaire', 'ex/tc/rap', true, true],
            ['REV', 'Feuille de révision', 'ex/tc/rev', true, true],
            ['SYNTH', 'Note de synthèse', 'ex/tc/syn', true, true],
        ]],
        'PERMANENT' => ['Dossier permanent', 'client', [
            ['STATUTS', 'Statuts, PV d\'AG, RCCM', 'perm/jur', false, false],
            ['DFE', 'Document fiscal permanent (DFE, attestation)', 'perm/fis', false, false],
            ['SOC-P', 'Document social permanent (CNPS, convention)', 'perm/soc', false, false],
            ['CPT', 'Plan de comptes, procédure comptable', 'perm/cpt', false, true],
            ['RIB', 'RIB, convention ou prêt bancaire', 'perm/bq', false, false],
            ['LM', 'Lettre de mission', 'perm/rel/lm', true, false],
            ['KYC', 'Pièce KYC (identité dirigeant, BE)', 'perm/rel/kyc', false, true],
            ['HON', 'Facture d\'honoraires du cabinet', 'perm/rel/hon', true, false],
        ]],
        'AUTRE' => ['Autre', 'client', [
            ['NC', 'Je ne sais pas (À classer)', 'inbox', false, false],
        ]],
        'CABINET' => ['Gestion interne', 'cabinet', [
            ['DIR', 'Document de direction, PV interne', 'cab/dir', false, true],
            ['RH-CAB', 'Document RH du personnel', 'cab/rh', false, true],
            ['FIN', 'Facture ou pièce comptable du cabinet', 'cab/fin', false, true],
            ['QUAL', 'Qualité, assurance, conformité', 'cab/qua', false, true],
            ['MODELE', 'Modèle de document', 'cab/mod', false, true],
            ['DOC', 'Documentation, veille', 'cab/doc', false, true],
            ['COM', 'Proposition commerciale', 'cab/com', false, true],
            ['ARCH', 'Archive d\'un client sorti', 'cab/arc', false, true],
        ]],
    ];

    /**
     * Référentiel d'une organisation de type « entreprise » (02/12/2026) : documents internes rangés
     * dans les rubriques de l'Espace Entreprise (« cab/… »). Même structure que REFERENTIAL.
     *
     * @var array<string, array{0: string, 1: string, 2: list<array{0: string, 1: string, 2: string, 3: bool, 4: bool}>}>
     */
    public const ENTREPRISE = [
        'ADMIN' => ['Administratif', 'cabinet', [
            ['COURRIER', 'Courrier entrant ou sortant', 'cab/adm', false, false],
            ['ATTEST', 'Attestation, certificat, agrément', 'cab/adm', false, false],
            ['ASSUR', 'Police ou attestation d\'assurance', 'cab/adm', false, false],
        ]],
        'FINANCE' => ['Finances et comptabilité', 'cabinet', [
            ['FACT-FRS', 'Facture fournisseur', 'cab/fin', true, false],
            ['FACT-CLI', 'Facture client', 'cab/fin', false, false],
            ['REL-BQ', 'Relevé bancaire', 'cab/fin', false, false],
            ['NDF', 'Note de frais', 'cab/fin', true, false],
            ['BUDGET', 'Budget, prévision, tableau de bord', 'cab/fin', false, false],
            ['FISC', 'Déclaration fiscale', 'cab/fin', true, false],
            ['ETATS', 'États financiers', 'cab/fin', true, false],
        ]],
        'JURIDIQUE' => ['Juridique', 'cabinet', [
            ['STATUTS', 'Statuts, RCCM, PV d\'assemblée', 'cab/jur', false, false],
            ['LITIGE', 'Contentieux, mise en demeure', 'cab/jur', false, false],
            ['PV', 'PV de réunion, décision de direction', 'cab/dir', false, false],
        ]],
        'CONTRATS' => ['Contrats', 'cabinet', [
            ['CONTRAT', 'Contrat', 'cab/ctr', true, false],
            ['AVENANT', 'Avenant', 'cab/ctr', true, false],
            ['CONV', 'Convention, accord-cadre', 'cab/ctr', true, false],
        ]],
        'COMMERCIAL' => ['Commercial', 'cabinet', [
            ['DEVIS', 'Devis, offre commerciale', 'cab/com', false, false],
            ['BC', 'Bon de commande', 'cab/com', true, false],
            ['BL', 'Bon de livraison, réception', 'cab/com', false, false],
            ['AO', 'Appel d\'offres, soumission', 'cab/com', false, false],
        ]],
        'RH' => ['Ressources humaines', 'cabinet', [
            ['CTR-TRAV', 'Contrat de travail', 'cab/rh', true, false],
            ['BULL', 'Bulletin de paie', 'cab/rh', false, false],
            ['DOSS-SAL', 'Dossier du salarié', 'cab/rh', false, false],
            ['DECL-SOC', 'Déclaration sociale (CNPS)', 'cab/rh', true, false],
        ]],
        'QUALITE' => ['Qualité et procédures', 'cabinet', [
            ['PROC', 'Procédure, politique interne', 'cab/qua', true, false],
            ['RAPPORT', 'Rapport, audit interne', 'cab/qua', false, false],
        ]],
        'MODELES' => ['Modèles', 'cabinet', [
            ['MODELE', 'Modèle de document', 'cab/mod', false, false],
        ]],
        'AUTRE' => ['Autre', 'cabinet', [
            ['DIVERS', 'Autre document', 'cab/adm', false, false],
        ]],
        // 07/12/2026 (série 2, point 9) : documents visibles par tous les membres de l'organisation.
        'PARTAGE' => ['Documents partagés avec tous', 'cabinet', [
            ['PARTAGE', 'Document partagé avec tous', 'cab/shr', false, false],
        ]],
    ];

    /**
     * Crée la liste pour une compagnie (sans toucher aux catégories et types déjà présents).
     *
     * Depuis le 04/12/2026, chaque organisation reçoit TOUS les types de la plateforme dont le dossier
     * de rangement existe dans son arborescence : d'abord le référentiel de sa nature (cabinet ou
     * entreprise), puis les types de l'autre référentiel qui y trouvent leur place (par exemple les
     * contrats ou le courrier pour un cabinet). Un type sans dossier possible n'est jamais créé.
     */
    public function seedForCompany(int $companyId): void
    {
        $type = Company::query()->whereKey($companyId)->first()?->organizationType() ?? OrganizationType::Cabinet;
        [$primary, $secondary] = $type === OrganizationType::Entreprise
            ? [self::ENTREPRISE, self::REFERENTIAL]
            : [self::REFERENTIAL, self::ENTREPRISE];
        $targets = array_column(DocumentTree::targets($type), 'key');
        $position = (int) DocumentType::withoutGlobalScope(CompanyScope::class)->where('company_id', $companyId)->max('position');
        $position = $position > 0 ? $position + 1 : 0;

        foreach ([$primary, $secondary] as $index => $referential) {
            foreach ($referential as $code => [$name, $space, $types]) {
                $types = array_values(array_filter($types, fn (array $t) => in_array($t[2], $targets, true)));

                if ($types === []) {
                    continue;
                }

                $category = DocumentCategory::withoutGlobalScope(CompanyScope::class)->firstOrCreate(
                    ['company_id' => $companyId, 'code' => $code],
                    ['name' => $name],
                );

                foreach ($types as [$typeCode, $typeName, $target, $requiresValidation, $cabinetOnly]) {
                    $existing = DocumentType::withoutGlobalScope(CompanyScope::class)
                        ->where('company_id', $companyId)->where('code', $typeCode)->exists();

                    if ($existing) {
                        continue;
                    }

                    DocumentType::withoutGlobalScope(CompanyScope::class)->forceCreate([
                        'company_id' => $companyId,
                        'code' => $typeCode,
                        'document_category_id' => $category->id,
                        // Type venu de l'autre référentiel : son espace suit son dossier de rangement.
                        'space' => $index === 0 ? $space : (str_starts_with($target, 'cab/') ? 'cabinet' : 'client'),
                        'name' => $typeName,
                        'target' => $target,
                        'cabinet_only' => $cabinetOnly,
                        'position' => $position++,
                        'requires_validation' => $requiresValidation,
                    ]);
                }
            }
        }
    }
}
