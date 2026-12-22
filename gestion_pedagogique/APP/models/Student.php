<?php

namespace App\Models;

use App\Core\Model;

final class Student extends Model
{
    public function profile(int $userId): ?array
    {
        return $this->row(
            'SELECT id_etudiant, CNE, nom, prenom, date_naissance,
                    telephone, adresse
             FROM Etudiant
             WHERE id_utilisateur = ?',
            [$userId]
        );
    }

    /**
     * Récupérer le niveau de formation de l'étudiant.
     */
    public function formationLevel(int $studentId): ?string
    {
        $level = $this->scalar(
            'SELECT fo.niveau
             FROM Inscription i
             JOIN Filiere f
               ON f.id_filiere = i.id_filiere
             JOIN Formation fo
               ON fo.id_formation = f.id_formation
             WHERE i.id_etudiant = ?
               AND i.statut = "VALIDEE"
             ORDER BY i.id_inscription DESC
             LIMIT 1',
            [$studentId]
        );

        return $level !== false && $level !== null
            ? trim((string) $level)
            : null;
    }

    /**
     * Modules et notes de l'étudiant.
     */
    
/**
 * Modules et notes de l'étudiant.
 */
public function academicRows(int $studentId, string $page): array
{
    if ($page === 'evaluations') {
        return [];
    }

    $select = match ($page) {
        'modules' => 'SELECT
                        m.code_module,
                        m.nom_module,
                        f.nom_filiere,
                        a.libelle AS annee,
                        s.libelle AS semestre,
                        en.coefficient_module,
                        en.statut AS statut_enseignement,
                        CONCAT(ens.prenom, " ", ens.nom) AS enseignant',

        'grades' => 'SELECT
                        en.id_enseignement,
                        m.code_module,
                        m.nom_module,
                        s.libelle AS semestre,
                        s.numero_semestre,
                        fom.niveau,
                        n.valeur,
                        n.date_saisie,
                        n.statut_validation',

        default => null,
    };

    if ($select === null) {
        return [];
    }

    $joins = ' FROM Inscription i

               JOIN Enseignement en
                 ON en.id_filiere = i.id_filiere
                AND en.id_annee = i.id_annee

               JOIN Module m
                 ON m.id_module = en.id_module

               JOIN Filiere f
                 ON f.id_filiere = en.id_filiere

               JOIN Formation fom
                 ON fom.id_formation = f.id_formation

               JOIN Annee_univ a
                 ON a.id_annee = en.id_annee

               JOIN Semestre s
                 ON s.id_semestre = en.id_semestre';

    if ($page === 'modules') {
        $joins .= '
            LEFT JOIN Enseignant ens
                ON ens.id_enseignant = en.id_enseignant';

    } elseif ($page === 'grades') {
        $joins .= '
            LEFT JOIN Note n
                ON n.id_enseignement = en.id_enseignement
               AND n.id_inscription = i.id_inscription
               AND n.statut_validation = "VALIDEE"';
    }

    $sql = $select . $joins . '
            WHERE i.id_etudiant = ?
              AND i.statut = "VALIDEE"';

    $params = [$studentId];

    // Limiter les modules aux semestres du niveau de formation.
    if ($page === 'modules') {
        $level = $this->formationLevel($studentId);

        $semesterRange = match (trim((string) $level)) {
            '1ère année DEUG' => [1, 2],
            '2ème année DEUG' => [3, 4],
            'Licence' => [5, 6],
            '1ère année Master' => [7, 8],
            '2ème année Master' => [9, 10],
            default => null,
        };

        if ($semesterRange !== null) {
            $sql .= ' AND s.numero_semestre BETWEEN ? AND ?';
            $params[] = $semesterRange[0];
            $params[] = $semesterRange[1];
        }
    }

    $sql .= match ($page) {
        'modules' => '
            ORDER BY a.date_debut DESC,
                     s.numero_semestre,
                     m.nom_module',

        'grades' => '
            ORDER BY s.numero_semestre,
                     m.nom_module',

        default => '',
    };

    return $this->rows($sql, $params);
}


    /**
     * Statistiques de l'étudiant.
     */
    public function stats(int $studentId): array
    {
        $modules = (int) $this->scalar(
            'SELECT COUNT(DISTINCT en.id_enseignement)
             FROM Inscription i
             JOIN Enseignement en
               ON en.id_filiere = i.id_filiere
              AND en.id_annee = i.id_annee
             WHERE i.id_etudiant = ?
               AND i.statut = "VALIDEE"',
            [$studentId]
        );

        $grades = (int) $this->scalar(
            'SELECT COUNT(*)
             FROM Note n
             JOIN Inscription i
               ON i.id_inscription = n.id_inscription
             WHERE i.id_etudiant = ?
               AND i.statut = "VALIDEE"
               AND n.statut_validation = "VALIDEE"',
            [$studentId]
        );

        return [$modules, $grades];
    }

    /**
     * Tableau de bord étudiant.
     */
    public function dashboard(int $studentId): array
    {
        $kpis = [
            'modules' => (int) $this->scalar(
                'SELECT COUNT(DISTINCT en.id_enseignement)
                 FROM Inscription i
                 JOIN Enseignement en
                   ON en.id_filiere = i.id_filiere
                  AND en.id_annee = i.id_annee
                 WHERE i.id_etudiant = ?
                   AND i.statut = "VALIDEE"',
                [$studentId]
            ),

            'upcoming' => 0,

            'grades' => (int) $this->scalar(
                'SELECT COUNT(*)
                 FROM Note n
                 JOIN Inscription i
                   ON i.id_inscription = n.id_inscription
                 WHERE i.id_etudiant = ?
                   AND i.statut = "VALIDEE"
                   AND n.statut_validation = "VALIDEE"',
                [$studentId]
            ),

            'average' => $this->scalar(
                'SELECT ROUND(AVG(n.valeur), 2)
                 FROM Note n
                 JOIN Inscription i
                   ON i.id_inscription = n.id_inscription
                 WHERE i.id_etudiant = ?
                   AND i.statut = "VALIDEE"
                   AND n.statut_validation = "VALIDEE"',
                [$studentId]
            ),
        ];

        return [
            'kpis' => $kpis,

            'charts' => [
                'averageByModule' => $this->rows(
                    'SELECT
                        m.code_module AS label,
                        ROUND(AVG(n.valeur), 2) AS value
                     FROM Note n
                     JOIN Enseignement en
                       ON en.id_enseignement = n.id_enseignement
                     JOIN Module m
                       ON m.id_module = en.id_module
                     JOIN Inscription i
                       ON i.id_inscription = n.id_inscription
                     WHERE i.id_etudiant = ?
                       AND i.statut = "VALIDEE"
                       AND n.statut_validation = "VALIDEE"
                     GROUP BY m.id_module, m.code_module
                     ORDER BY m.code_module',
                    [$studentId]
                ),

                'gradesByEvaluation' => $this->rows(
                    'SELECT
                        m.code_module AS label,
                        n.valeur AS value
                     FROM Note n
                     JOIN Enseignement en
                       ON en.id_enseignement = n.id_enseignement
                     JOIN Module m
                       ON m.id_module = en.id_module
                     JOIN Inscription i
                       ON i.id_inscription = n.id_inscription
                     WHERE i.id_etudiant = ?
                       AND i.statut = "VALIDEE"
                       AND n.statut_validation = "VALIDEE"
                     ORDER BY n.date_saisie DESC,
                              n.id_note DESC
                     LIMIT 8',
                    [$studentId]
                ),

                'evaluationsByType' => [],

                'upcomingByMonth' => [],
            ],

            'upcomingEvaluations' => [],

            'recentGrades' => $this->rows(
                'SELECT
                    m.code_module,
                    m.nom_module,
                    n.valeur,
                    n.valeur AS resultat_sur_20,
                    20 AS note_max,
                    n.date_saisie
                 FROM Note n
                 JOIN Enseignement en
                   ON en.id_enseignement = n.id_enseignement
                 JOIN Module m
                   ON m.id_module = en.id_module
                 JOIN Inscription i
                   ON i.id_inscription = n.id_inscription
                 WHERE i.id_etudiant = ?
                   AND i.statut = "VALIDEE"
                   AND n.statut_validation = "VALIDEE"
                 ORDER BY n.date_saisie DESC,
                          n.id_note DESC
                 LIMIT 5',
                [$studentId]
            ),
        ];
    }

    /**
     * Exécuter une requête retournant une seule valeur.
     */
    private function scalar(string $sql, array $params): mixed
    {
        $query = $this->db->prepare($sql);
        $query->execute($params);

        return $query->fetchColumn();
    }
}
