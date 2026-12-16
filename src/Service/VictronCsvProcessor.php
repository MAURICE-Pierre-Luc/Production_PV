<?php

namespace App\Service;

use App\Repository\ImportRepository;
use Symfony\Component\HttpKernel\KernelInterface;
use Doctrine\ORM\EntityManagerInterface;
use DateTimeInterface;

use App\Repository\GrilleTarifaireRepository;
use App\Repository\JourRepository;

use App\Entity\Jour;
use App\Entity\ProductionJour;
use App\Entity\ConsommationJour;
use App\Entity\BatterieJour;
use App\Entity\VeJour;

use App\Enum\TypeHoraire;
use App\Enum\CouleurJour;

class VictronCsvProcessor
{

    private array $previousValues = [];                // key → previous kWh value
    private array $previousPower = ['import' => null, 'consommation' => null];
    private ?\DateTimeInterface $previousTimestampImport = null;
    private ?\DateTimeInterface $previousTimestampConsommation = null;

    private string $projectDir;

    private ?string $previousDate = null;

    private ?TypeHoraire $currentHourtype = null;

    private ?float $puissanceAc = null;
    private ?float $puissanceDc = null;

    private ?\DateTime $dateDebut = null;
    private ?\DateTime $dateFin = null;

    private ?\DateTimeZone $fuseau = null;

    private ?array $plagesHoraires = [];

    private array $donneesJour;

    private array $colonnesVoulues = 
    [
            // PRODUCTION_JOUR
            [
                'source' => 'Solar Charger [279]',
                'mesure' => 'User yield',
                'cible' => 'energie_prod',
                'type' => 'kWh',
            ],
            [
                'source' => 'PV Inverter [20]',
                'mesure' => 'L1 Energy',
                'cible' => 'energie_prod',
                'type' => 'kWh',
            ],
            [
                'source' => 'System overview [0]',
                'mesure' => 'PV - AC-coupled on output L1',
                'cible' => 'puissance_prod',
                'type' => 'W',
            ],
            [
                'source' => 'System overview [0]',
                'mesure' => 'PV - DC-coupled',
                'cible' => 'puissance_prod',
                'type' => 'W',
            ],

            // CONSOMMATION_JOUR
            [
                'source' => 'System overview [0]',
                'mesure' => 'Grid L1',
                'cible' => 'puissance_importe',
                'type' => 'W',
            ],
            [
                'source' => 'System overview [0]',
                'mesure' => 'AC Consumption L1',
                'cible' => 'puissance_consomme',
                'type' => 'W',
            ],

            // BATTERIE_JOUR
            [
                'source' => 'Battery Monitor [512]',
                'mesure' => 'State of charge',
                'cible' => 'batterie',
                'type' => '%',
            ],
            [
                'source' => 'Battery Monitor [512]',
                'mesure' => 'State of health',
                'cible' => 'batterie',
                'type' => '%',
            ],
            [
                'source' => 'Battery Monitor [512]',
                'mesure' => 'Battery temperature',
                'cible' => 'batterie',
                'type' => 'C',
            ],
            [
                'source' => 'Battery Monitor [512]',
                'mesure' => 'Low voltage alarm',
                'cible' => 'batterie',
                'type' => 'alarm',
            ],
            [
                'source' => 'Battery Monitor [512]',
                'mesure' => 'Low battery temperature alarm',
                'cible' => 'batterie',
                'type' => 'alarm',
            ],
            [
                'source' => 'Battery Monitor [512]',
                'mesure' => 'High battery temperature alarm',
                'cible' => 'batterie',
                'type' => 'alarm',
            ],
            [
                'source' => 'Battery Monitor [512]',
                'mesure' => 'Cell Imbalance alarm',
                'cible' => 'batterie',
                'type' => 'alarm',
            ],
            [
                'source' => 'Battery Monitor [512]',
                'mesure' => 'High charge current alarm',
                'cible' => 'batterie',
                'type' => 'alarm',
            ],
            [
                'source' => 'Battery Monitor [512]',
                'mesure' => 'High discharge current alarm',
                'cible' => 'batterie',
                'type' => 'alarm',
            ],
            [
                'source' => 'Battery Monitor [512]',
                'mesure' => 'High charge temperature alarm',
                'cible' => 'batterie',
                'type' => 'alarm',
            ],
            [
                'source' => 'Battery Monitor [512]',
                'mesure' => 'Low charge temperature alarm',
                'cible' => 'batterie',
                'type' => 'alarm',
            ],
            [
                'source' => 'Battery Monitor [512]',
                'mesure' => 'Internal Failure',
                'cible' => 'batterie',
                'type' => 'alarm',
            ],
            // VE_JOUR
            [
                'source' => 'EV Charging Station [40]',
                'mesure' => 'Forward energy',
                'cible' => 'ev',
                'type' => 'kWh',
            ],
        ];

    public function __construct(private ImportRepository $importRepository, KernelInterface $kernel, private GrilleTarifaireRepository $grilleTarifaireRepository, private JourRepository $jourRepository, private EntityManagerInterface $entityManager)
    {
        $this->projectDir = $kernel->getProjectDir();
        $this->donneesJour = $this->resetDonnesJour();
    }

    private function resetDonnesJour(): array
    {
        return [
            'batterie' => [
                'soc_min' => null,
                'soc_max' => null,
                'soh' => null,
                'temp_min' => null,
                'temp_max' => null,
                'nb_alarmes' => 0,
            ],
            'consommation' => [
                'energie_consommee_hc' => 0,
                'energie_consommee_hp' => 0,
            ],
            'import' => [
                'energie_importe_hc' => 0,
                'energie_importe_hp' => 0,
            ],
            'production' => [
                'energie_prod_hp' => 0,
                'energie_prod_hc' => 0,
                'puissance_max' => 0,
                'heure_puissance_max' => null,
            ],
            've' => [
                'energie_hc' => 0,
                'energie_hp' => 0,
            ],
        ];
    }

    private function resetEtat(): void
    {
        $this->previousDate = null;
        $this->currentHourtype = null;
        $this->puissanceAc = null;
        $this->puissanceDc = null;

        $this->previousValues = [];
        $this->previousPower = ['import' => null, 'consommation' => null];
        $this->previousTimestampImport = null;
        $this->previousTimestampConsommation = null;

        $this->dateDebut = null;
        $this->dateFin = null;
        $this->plagesHoraires = [];
        $this->donneesJour = $this->resetDonnesJour();
    }

    private function getFilePath(int $importId): string
    {
        return $this->projectDir . '/var/imports/' . $importId . '.csv';
    }

    private function getJourTempo(DateTimeInterface $t): string
    {
        $jour = \DateTimeImmutable::createFromInterface($t);

        if ((int) $jour->format('G') < 6) {
            $jour = $jour->modify('-1 day');
        }
        return $jour->format('Y-m-d');
    }

    private function getPlagesHoraires(string $date): array
    {
        return $this->plagesHoraires[$date] ??= $this->grilleTarifaireRepository->trouverPlagesHoraires(new \DateTimeImmutable($date));
    }

    private function getHourType(array $plages, string $heure): TypeHoraire
    {
        foreach ($plages as $plage) {
            $deb = $plage['deb']->format('H:i:s');
            $fin = $plage['fin']->format('H:i:s');

            if ($fin === '00:00:00') {
                $fin = '24:00:00'; // minuit = fin de journée
            }
            if ($heure >= $deb && $heure < $fin) {
                return $plage['type'];
            }
        }
        return TypeHoraire::HP;
    }

    private function extractDateTime(array $ligne, int $indexHorodatage): ?\DateTime
    {

        $horodatage = $ligne[$indexHorodatage] ?? null;

        if ($horodatage === null || $horodatage === '') {
            return null;
        }

        $this->fuseau ??= new \DateTimeZone('Europe/Paris');

        return \DateTime::createFromFormat('Y-m-d H:i:s', $horodatage, $this->fuseau) ?: null;
    }

    private function getColonnesIndex(array $sources, array $mesures): array
    {

        $colonnesRetenues = [];

        foreach ($sources as $index => $source) {
            $mesure = $mesures[$index] ?? null;

            foreach ($this->colonnesVoulues as $colonneVoulue) {

                if (trim($source) === trim($colonneVoulue['source']) && trim($mesure) === trim($colonneVoulue['mesure'])) {
                    $colonnesRetenues[$index] = $colonneVoulue;
                    break;
                }
            }
        }
        return $colonnesRetenues;
    }

    private function getTempoColor(DateTimeInterface $date): CouleurJour
    {

        $url = 'https://www.api-couleur-tempo.fr/api/jourTempo/' . $date->format('Y-m-d');
        $json = @file_get_contents($url);
        $data = $json !== false ? json_decode($json, true) : null;

        return match ($data['codeJour'] ?? 0) {
            1 => CouleurJour::BLEU,
            2 => CouleurJour::BLANC,
            3 => CouleurJour::ROUGE,
            default => CouleurJour::INCONNU,
        };
    }

    private function handleColumn(array $colonneInfo, mixed $value, DateTimeInterface $timestamp): void
    {
        // Cast numeric values – the CSV reader returns strings
        if (is_numeric($value)) {
            $numeric = (float) $value;
        } else {
            $numeric = $value;          // alarms stay as string
        }

        switch ($colonneInfo['type']) {
            case 'kWh':
                $this->handleKwh($colonneInfo, $numeric);
                break;

            case 'W':
                $this->handleW($colonneInfo, $numeric, $timestamp);
                break;

            case '%':
            case 'C':
                // battery SOC / SOH / temperature
                if (is_numeric($value)) {
                    $this->handleBattery($colonneInfo, (float) $value);
                }
                break;

            case 'alarm':
                $this->handleAlarm($colonneInfo, $value);
                break;
        }
    }

    public function traiterCSV(int $importId): array
    {

        $chemin = $this->getFilePath($importId);

        if (!is_readable($chemin)) {
            throw new \RuntimeException('Impossible d\'ouvrir le fichier CSV, le chemin n\'existe pas.');
        }

        $fichier = fopen($chemin, 'r');

        if ($fichier === false) {
            throw new \RuntimeException('Impossible d\'ouvrir le fichier CSV, echec d\'ouverutre du fichier.');
        }

        $sources = fgetcsv($fichier, null, ',', '"', ''); // On charge la ligne des sources de meusure des données
        $mesures = fgetcsv($fichier, null, ',', '"', ''); // On charge la ligne des mesures


        //Si il nous manque l'une ou l'autres des lignes on ne peut pas identifier les colonnes correctement donc on annule le traitement du fichier
        if ($sources === false || $mesures === false) {
            fclose($fichier);
            throw new \RuntimeException('Le fichier CSV ne contient pas les en-têtes attendues.');
        }

        $colonnesRetenues = $this->getColonnesIndex($sources, $mesures);

        if (count($colonnesRetenues) !== count($this->colonnesVoulues)) {
            fclose($fichier);

            throw new \RuntimeException(
                'Certaines colonnes nécessaires sont absentes du CSV.'
            );
        }

        fgetcsv($fichier, null, ',', '"', ''); // On saute la ligne avec les unités

        $prevDay = null;
        $currentPlages = [];

        $this->resetEtat();

        $indexHorodatage = 0;

        while (($ligne = fgetcsv($fichier, null, ',', '"', '')) !== false) {

            $timestamp = $this->extractDateTime($ligne, $indexHorodatage);
            if ($timestamp === null) {
                continue;
            }

            // The day (in the Victron sense: midnight is 06:00)
            $day = $this->getJourTempo($timestamp);

            /* ---- Detect a new calendar day ------------------- */
            if ($prevDay !== null && $day !== $prevDay) {
                // We have finished a full day thus we persist it
                $this->previousDate = $prevDay;
                $this->sauvegarderJour();

                // Reset everything that is per‑day
                $this->donneesJour = $this->resetDonnesJour();
                $this->previousValues = [];        // if you keep the generic prev‑value array
                $this->puissanceAc = null;
                $this->puissanceDc = null;

                /* Reset *local* variables that belong to a day */
                $currentPlages = [];               // we’ll fill it again below
            }
            /* -------------------------------------------------- */

            // Keep the timestamp of the first line (used for return)
            if ($this->dateDebut === null) {
                $this->dateDebut = $timestamp;
            }

            // Update last processed timestamp
            $this->dateFin = $timestamp;

            // Hour type calculation – uses *local* cache if available
            if (!$currentPlages) {
                $currentPlages = $this->getPlagesHoraires($timestamp->format('Y-m-d'));
            }
            $this->currentHourtype = $this->getHourType($currentPlages, $timestamp->format('H:i:s'));


            foreach ($colonnesRetenues as $index => $colonneInfo) {
                $valeur = $ligne[$index] ?? null;
                if ($valeur === null || $valeur === '') {
                    continue;
                }
                $this->handleColumn($colonneInfo, $valeur, $timestamp);
            }
            $prevDay = $day;
        }

        // Persist the *last* day after the loop ends
        if ($prevDay !== null) {
            $this->previousDate = $prevDay;
            $this->sauvegarderJour();
        }

        fclose($fichier);

        return [
            'dateDebut' => $this->dateDebut,
            'dateFin' => $this->dateFin,
        ];
    }

    private function handleKwh(array $info, float $value): void
    {
        // Production from Solar Charger or PV Inverter
        if ($info['cible'] === 'energie_prod') {
            $key = $info['source'];              // e.g. "Solar Charger [279]"
            $prev = $this->previousValues[$key] ?? null;

            if ($prev !== null) {
                $diff = $value - $prev;
                if ($diff >= 0) {
                    $bucket = $this->currentHourtype === TypeHoraire::HC
                        ? 'energie_prod_hc' : 'energie_prod_hp';
                    $this->donneesJour['production'][$bucket] += $diff;
                }
            }

            // remember the current value for the next row
            $this->previousValues[$key] = $value;
        }

        // Forward energy from EV charger
        if ($info['cible'] === 'ev') {
            $prev = $this->previousValues['forward_energy'] ?? null;

            if ($prev !== null) {
                $diff = $value - $prev;
                if ($diff >= 0) {
                    $bucket = $this->currentHourtype === TypeHoraire::HC
                        ? 'energie_hc' : 'energie_hp';
                    $this->donneesJour['ve'][$bucket] += $diff;
                }
            }

            $this->previousValues['forward_energy'] = $value;
        }
    }

    private function handleW(array $info, float $value, DateTimeInterface $timestamp): void
    {
        switch ($info['cible']) {
            case 'puissance_importe':
                $this->integrateAndAccumulate(
                    currentPower: $value,
                    timestamp: $timestamp,
                    previousPower: $this->previousPower['import'],
                    previousTimestamp: $this->previousTimestampImport,
                    accumulator: fn(float $energy) => (
                        $this->currentHourtype === TypeHoraire::HC
                        ? $this->donneesJour['import']['energie_importe_hc'] += $energy
                        : $this->donneesJour['import']['energie_importe_hp'] += $energy
                    )
                );
                $this->previousPower['import'] = $value;
                $this->previousTimestampImport = $timestamp;
                break;

            case 'puissance_consomme':
                $this->integrateAndAccumulate(
                    currentPower: $value,
                    timestamp: $timestamp,
                    previousPower: $this->previousPower['consommation'],
                    previousTimestamp: $this->previousTimestampConsommation,
                    accumulator: fn(float $energy) => (
                        $this->currentHourtype === TypeHoraire::HC
                        ? $this->donneesJour['consommation']['energie_consommee_hc'] += $energy
                        : $this->donneesJour['consommation']['energie_consommee_hp'] += $energy
                    )
                );
                $this->previousPower['consommation'] = $value;
                $this->previousTimestampConsommation = $timestamp;
                break;

            case 'puissance_prod':
                // AC / DC coupling – keep the current values until both are known
                if ($info['mesure'] === 'PV - AC-coupled on output L1') {
                    $this->puissanceAc = $value;
                } elseif ($info['mesure'] === 'PV - DC-coupled') {
                    $this->puissanceDc = $value;
                }

                if ($this->puissanceAc !== null && $this->puissanceDc !== null) {
                    $total = $this->puissanceAc + $this->puissanceDc;
                    if ($total > $this->donneesJour['production']['puissance_max']) {
                        $this->donneesJour['production']['puissance_max'] = $total;
                        // store the time as a string – the original code used this format
                        $this->donneesJour['production']['heure_puissance_max'] =
                            $timestamp->format('H:i:s');
                    }
                }
                break;
        }
    }

    private function handleBattery(array $info, float $value): void
    {
        switch ($info['mesure']) {
            case 'State of charge':
                $this->donneesJour['batterie']['soc_min'] =
                    $this->donneesJour['batterie']['soc_min'] === null ? $value : min($this->donneesJour['batterie']['soc_min'], $value);

                $this->donneesJour['batterie']['soc_max'] =
                    $this->donneesJour['batterie']['soc_max'] === null ? $value : max($this->donneesJour['batterie']['soc_max'], $value);
                break;

            case 'State of health':
                $this->donneesJour['batterie']['soh'] = $value;
                break;

            case 'Battery temperature':
                $this->donneesJour['batterie']['temp_min'] =
                    $this->donneesJour['batterie']['temp_min'] === null ? $value : min($this->donneesJour['batterie']['temp_min'], $value);

                $this->donneesJour['batterie']['temp_max'] =
                    $this->donneesJour['batterie']['temp_max'] === null ? $value : max($this->donneesJour['batterie']['temp_max'], $value);
                break;
        }
    }

    private function handleAlarm(array $info, mixed $value): void
    {

        if ($value !== 'No alarm') {
            $this->donneesJour['batterie']['nb_alarmes']++;
        }
    }

    // Generic helper for the W to kWh conversion.
    private function integrateAndAccumulate(float $currentPower, DateTimeInterface $timestamp, ?float $previousPower, ?DateTimeInterface $previousTimestamp, callable $accumulator): void
    {
        if ($previousPower === null || $previousTimestamp === null) {
            return;
        }

        $seconds = $timestamp->getTimestamp() - $previousTimestamp->getTimestamp();
        if ($seconds <= 0) {
            return; // safety guard – should never happen with a correct CSV
        }

        $avg = ($currentPower + $previousPower) / 2;
        $energy = ($avg * $seconds) / 3600000; // kWh

        // callback lets the caller decide where to put the value
        ($accumulator)($energy);
    }


    private function sauvegarderJour(): void
    {

        $date = \DateTime::createFromFormat('!Y-m-d', $this->previousDate);

        if ($date === false) {
            throw new \RuntimeException(
                'Date invalide : ' . $this->previousDate
            );
        }


        $jour = $this->entityManager
            ->createQuery('SELECT j FROM App\Entity\Jour j WHERE j.dateJour = :d')
            ->setParameter('d', $date, \Doctrine\DBAL\Types\Types::DATE_MUTABLE)
            ->getOneOrNullResult();

        error_log(sprintf('[import] jour=%s existant=%s', $date->format('Y-m-d'), $jour ? 'oui' : 'non'));

        if ($jour === null) {
            $jour = new Jour();
            $jour->setDateJour($date);
        }

        $jour->setCouleur($this->getTempoColor($date));

        // Production solaire
        $jour->setProductionEnergieHC(
            $this->donneesJour['production']['energie_prod_hc'] !== null
            ? (string) $this->donneesJour['production']['energie_prod_hc']
            : null
        );

        $jour->setProductionEnergieHP(
            $this->donneesJour['production']['energie_prod_hp'] !== null
            ? (string) $this->donneesJour['production']['energie_prod_hp']
            : null
        );

        $jour->setProductionPuissanceMax(
            $this->donneesJour['production']['puissance_max'] !== null
            ? (string) $this->donneesJour['production']['puissance_max']
            : null
        );

        if ($this->donneesJour['production']['heure_puissance_max'] !== null) {
            $heure = \DateTime::createFromFormat(
                '!H:i:s',
                $this->donneesJour['production']['heure_puissance_max']
            );

            if ($heure !== false) {
                $jour->setProductionHeurePuissanceMax($heure);
            }
        }

        // Consommation du réseau
        $jour->setEnergieImporteeHC(
            $this->donneesJour['import']['energie_importe_hc'] !== null
            ? (string) $this->donneesJour['import']['energie_importe_hc']
            : null
        );

        $jour->setEnergieImporteeHP(
            $this->donneesJour['import']['energie_importe_hp'] !== null
            ? (string) $this->donneesJour['import']['energie_importe_hp']
            : null
        );

        // Consommation de la maison
        $jour->setEnergieConsommeeHC(
            $this->donneesJour['consommation']['energie_consommee_hc'] !== null
            ? (string) $this->donneesJour['consommation']['energie_consommee_hc']
            : null
        );

        $jour->setEnergieConsommeeHP(
            $this->donneesJour['consommation']['energie_consommee_hp'] !== null
            ? (string) $this->donneesJour['consommation']['energie_consommee_hp']
            : null
        );

        // Batterie
        $jour->setSocMin(
            $this->donneesJour['batterie']['soc_min'] !== null
            ? (string) $this->donneesJour['batterie']['soc_min']
            : null
        );

        $jour->setSocMax(
            $this->donneesJour['batterie']['soc_max'] !== null
            ? (string) $this->donneesJour['batterie']['soc_max']
            : null
        );

        $jour->setSoh(
            $this->donneesJour['batterie']['soh'] !== null
            ? (string) $this->donneesJour['batterie']['soh']
            : null
        );

        $jour->setTemperatureMin(
            $this->donneesJour['batterie']['temp_min'] !== null
            ? (string) $this->donneesJour['batterie']['temp_min']
            : null
        );

        $jour->setTemperatureMax(
            $this->donneesJour['batterie']['temp_max'] !== null
            ? (string) $this->donneesJour['batterie']['temp_max']
            : null
        );

        $jour->setNbAlarmes(
            $this->donneesJour['batterie']['nb_alarmes']
        );

        // Recharge du véhicule électrique
        $jour->setVeEnergieHC(
            $this->donneesJour['ve']['energie_hc'] !== null
            ? (string) $this->donneesJour['ve']['energie_hc']
            : null
        );

        $jour->setVeEnergieHP(
            $this->donneesJour['ve']['energie_hp'] !== null
            ? (string) $this->donneesJour['ve']['energie_hp']
            : null
        );

        $this->entityManager->persist($jour);
        $this->entityManager->flush();
    }
}
