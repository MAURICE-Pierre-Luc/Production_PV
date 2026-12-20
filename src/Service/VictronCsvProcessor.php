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

/**
 * VictronCsvProcessor
 *
 * Service chargé de la lecture et du traitement des fichiers CSV exportés par le système
 * Victron. Il gère l’état interne (valeurs précédentes, horodatages, type d’heure,
 * puissance AC/DC, fuseau horaire, plages horaires) ainsi que la persistance
 * quotidienne des données (production, consommation, import, batterie et VE).
 */
class VictronCsvProcessor
{
    /**
     * @var array Tableau associatif contenant les valeurs kWh précédentes. La clé est l'identifiant de la source/mesure.
     */
    private array $previousValues = [];

    /**
     * @var array Tableau contenant les puissances AC/DC précédentes pour import et consommation. Les clés sont 'import' et 'consommation'.
     */
    private array $previousPower = ['import' => null, 'consommation' => null];

    /**
     * @var \DateTimeInterface|null Horodatage précédent utilisé pour l'import.
     */
    private ?\DateTimeInterface $previousTimestampImport = null;

    /**
     * @var \DateTimeInterface|null Horodatage précédent utilisé pour la consommation.
     */
    private ?\DateTimeInterface $previousTimestampConsommation = null;

    /**
     * @var string Répertoire du projet (injecté via le Kernel).
     */
    private string $projectDir;

    /**
     * @var string|null Date de la dernière journée traitée, sous forme Y-m-d.
     */
    private ?string $previousDate = null;

    /**
     * @var TypeHoraire|null Type d’heure courant (HC ou HP) déterminé par getHourType().
     */
    private ?TypeHoraire $currentHourtype = null;

    /**
     * @var float|null Puissance AC précédente, utilisée pour les calculs d’énergie.
     */
    private ?float $puissanceAc = null;

    /**
     * @var float|null Puissance DC précédente, utilisée pour les calculs d’énergie.
     */
    private ?float $puissanceDc = null;

    /**
     * @var \DateTime|null Date/heure de début du traitement en cours.
     */
    private ?\DateTime $dateDebut = null;

    /**
     * @var \DateTime|null Date/heure de fin du traitement en cours.
     */
    private ?\DateTime $dateFin = null;

    /**
     * @var \DateTimeZone|null Fuseau horaire détecté lors de la première lecture.
     */
    private ?\DateTimeZone $fuseau = null;

    /**
     * @var array|null Tableau des plages horaires obtenues via GrilleTarifaireRepository.
     */
    private ?array $plagesHoraires = [];

    /**
     * @var array Tableau contenant les données agrégées pour la journée courante. Il est réinitialisé par resetDonnesJour() et rempli lors du traitement.
     */
    private array $donneesJour;

    /**
     * List of CSV columns that the processor is interested in.
     * Each element describes a column that must be present in the imported file.
     * The keys are:
     *   - source  – Device or component name as it appears in the header row.
     *   - mesure  – Measurement label for that column.
     *   - cible   – Logical target used by the processing logic(e.g. 'energie_prod', 'puissance_importe').
     *   - type    – Data type of the value:
     *                     * `kWh` – energy in kilowatt‑hours,
     *                     * `W`   – power in watts,
     *                     * `%`   – percentage values such as state of charge/health,
     *                     * `C`   – temperature in degrees Celsius,
     *                     * `alarm` – textual alarm status.
     *
     * The array is grouped into sections for readability:
     *   - Production data (solar charger, PV inverter)
     *   - Consumption data (grid import, AC consumption)
     *   - Battery metrics (SOC, SOH, temperature, alarms)
     *   - Electric‑vehicle charging
     *
     * Only columns that match an entry are processed; all others are ignored.
     *
     * @var array<int,array{source:string,mesure:string,cible:string,type:string}>
     */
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

    /**
     * Constructs a VictronCsvProcessor instance.
     *
     * @param ImportRepository           $importRepository      Repository used to retrieve import metadata.
     * @param KernelInterface            $kernel                Symfony kernel, provides project directory.
     * @param GrilleTarifaireRepository  $grilleTarifaireRepository  Repository for tariff grids (plages horaires).
     * @param JourRepository             $jourRepository       Repository for daily data persistence.
     * @param EntityManagerInterface     $entityManager        Doctrine entity manager used to persist entities.
     *
     * Side effects:
     * - Stores the project directory path in `$this->projectDir`.
     * - Initializes `$this->donneesJour` with default values by calling `resetDonnesJour()`.
     */
    public function __construct(
        private ImportRepository $importRepository,
        KernelInterface $kernel,
        private GrilleTarifaireRepository $grilleTarifaireRepository,
        private JourRepository $jourRepository,
        private EntityManagerInterface $entityManager
    ) {
        $this->projectDir = $kernel->getProjectDir();
        $this->donneesJour = $this->resetDonnesJour();
    }

    /**
     * Provides the initial structure for daily data (`$donneesJour`).
     *
     * @return array The default values for all sub‑arrays (battery, consumption, import, production and electric vehicle). All numeric counters start at 0; min/max fields are null.
     */
    private function resetDonnesJour(): array
    {
        return [
            'batterie' => [
                'soc_min'   => null,
                'soc_max'   => null,
                'soh'       => null,
                'temp_min'  => null,
                'temp_max'  => null,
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
                'energie_prod_hp'     => 0,
                'energie_prod_hc'     => 0,
                'puissance_max'       => 0,
                'heure_puissance_max' => null,
            ],
            've' => [
                'energie_hc' => 0,
                'energie_hp' => 0,
            ],
        ];
    }

    /**
     * Resets all transient state properties to their default values.
     *
     * Side effects:
     * - Clears dates, hour type, power measurements and timestamps.
     * - Reinitializes `$this->donneesJour` by calling `resetDonnesJour()`.
     */
    private function resetEtat(): void
    {
        $this->previousDate                = null;
        $this->currentHourtype             = null;
        $this->puissanceAc                 = null;
        $this->puissanceDc                 = null;

        $this->previousValues              = [];
        $this->previousPower               = ['import' => null, 'consommation' => null];
        $this->previousTimestampImport     = null;
        $this->previousTimestampConsommation = null;

        $this->dateDebut                    = null;
        $this->dateFin                      = null;
        $this->plagesHoraires               = [];
        $this->donneesJour                  = $this->resetDonnesJour();
    }

    /**
     * Builds the absolute file path for a given import identifier.
     *
     * @param int $importId Identifier of the import to locate.
     * @return string The full filesystem path to the CSV file.
     */
    private function getFilePath(int $importId): string
    {
        return $this->projectDir . '/var/imports/' . $importId . '.csv';
    }

    /**
     * Calculates the calendar day that a timestamp belongs to, with a 6 AM cut‑off.
     * If the hour of `$t` is earlier than 06:00, the method returns the previous calendar date; otherwise it returns the same date as in `$t`.
     *
     * @param DateTimeInterface $t The timestamp to evaluate.
     * @return string Formatted `Y-m-d` string representing the day.
     */
    private function getJourTempo(DateTimeInterface $t): string
    {
        $jour = \DateTimeImmutable::createFromInterface($t);

        if ((int) $jour->format('G') < 6) {
            $jour = $jour->modify('-1 day');
        }
        return $jour->format('Y-m-d');
    }

    /**
     * Retrieves the tariff grid time slots for a given date, caching results.
     * The first call loads data from `$this->grilleTarifaireRepository` and stores it in `$this->plagesHoraires`. Subsequent calls for the same date return the cached array without querying the repository again.
     *
     * @param string $date Date in `Y-m-d` format.
     * @return array Array of time slots, each containing 'deb', 'fin' and 'type'.
     */
    private function getPlagesHoraires(string $date): array
    {
        return $this->plagesHoraires[$date] ??= $this->grilleTarifaireRepository->trouverPlagesHoraires(new \DateTimeImmutable($date));
    }

    /**
     * Determines the hour type (HC or HP) for a given time string.
     * Iterates over `$plages`, normalizing midnight (`00:00:00`) to `24:00:00` so that the last slot of the day is inclusive. If `$heure` falls within any slot, returns its associated `TypeHoraire`. If no match, defaults to `TypeHoraire::HP`.
     *
     * @param array  $plages Array of time slots with keys 'deb', 'fin' and 'type'.
     * @param string $heure  Time in `H:i:s` format.
     * @return TypeHoraire The matched hour type or HP if none matches.
     */
    private function getHourType(array $plages, string $heure): TypeHoraire
    {
        foreach ($plages as $plage) {
            $deb = $plage['deb']->format('H:i:s');
            $fin = $plage['fin']->format('H:i:s');

            if ($fin === '00:00:00') {
                $fin = '24:00:00'; // midnight is the end of the day
            }
            if ($heure >= $deb && $heure < $fin) {
                return $plage['type'];
            }
        }
        return TypeHoraire::HP;
    }

    /**
     * Parses a timestamp from a CSV line.
     * If the specified index does not exist or is empty, returns null. The first successful parse also sets `$this->fuseau` to the Europe/Paris zone, which is reused for subsequent calls.
     *
     * @param array $ligne            Array representing a CSV row.
     * @param int   $indexHorodatage  Index of the timestamp column in `$ligne`.
     * @return \DateTime|null Parsed DateTime object or null if parsing fails.
     */
    private function extractDateTime(array $ligne, int $indexHorodatage): ?\DateTime
    {
        $horodatage = $ligne[$indexHorodatage] ?? null;

        if ($horodatage === null || $horodatage === '') {
            return null;
        }

        $this->fuseau ??= new \DateTimeZone('Europe/Paris');

        return \DateTime::createFromFormat('Y-m-d H:i:s', $horodatage, $this->fuseau) ?: null;
    }

    /**
     * Maps CSV column headers to the predefined columns of interest.
     * For each source in `$sources`, it attempts to find a matching entry (both source and measure trimmed) within `$this->colonnesVoulues`. When found, the entire definition from `$this->colonnesVoulues` is added to the result array under its original index. Unmatched columns are omitted.
     *
     * @param array $sources Array of source strings extracted from the CSV header.
     * @param array $mesures Array of measure strings extracted from the CSV header.
     * @return array Associative array mapping column indices to their definitions.
     */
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

    /**
     * Retrieves the colour associated with a given date by querying the external tempo API.
     *
     * @param DateTimeInterface $date The date to query (format Y-m-d).
     * @return CouleurJour The enum value corresponding to the retrieved `codeJour`. If the request fails or the code is unknown, returns CouleurJour::INCONNU.
     */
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

    /**
     * Dispatches a column value to the appropriate handler based on its type.
     *
     * @param array            $colonneInfo Array containing keys 'cible', 'type',
     *                                      and other metadata for the column.
     * @param mixed            $value      Raw value read from the CSV line.
     * @param DateTimeInterface $timestamp Timestamp of the current row.
     */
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

    /**
     * Processes a CSV file for the specified import ID and aggregates daily data.
     *
     * @param int $importId Identifier of the import whose CSV should be processed.
     * @return array Associative array containing 'dateDebut' and 'dateFin' timestamps that delimit the processed range. If no rows are present, both values will be null.
     *
     * Side effects:
     * - Resets internal state before processing.
     * - Persists a Jour entity for each calendar day encountered via `sauvegarderJour()`.
     * - Updates `$this->dateDebut` and `$this->dateFin` to the first and last timestamps processed.
     *
     * @throws \RuntimeException If the file cannot be opened or if header rows are missing/invalid.
     */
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
            'dateFin'   => $this->dateFin,
        ];
    }

    /**
     * Handles kWh measurements for production and EV charging.
     *
     * @param array  $info  Column metadata including 'cible', 'source'.
     * @param float  $value The numeric value read from the CSV.
     */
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

    /**
     * Handles power measurements (W) for import, consumption and production.
     *
     * @param array             $info      Column metadata including 'cible' and 'mesure'.
     * @param float             $value     Power value read from the CSV.
     * @param DateTimeInterface $timestamp Current row timestamp.
     */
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

    /**
     * Handles battery-related measurements (SOC, SOH, temperature).
     *
     * @param array  $info  Column metadata including 'mesure'.
     * @param float  $value Numeric measurement value.
     */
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

    /**
     * Increments the battery alarm counter when a real alarm is detected.
     *
     * @param array $info  Column metadata; not used directly but kept for API consistency.
     * @param mixed $value Value read from the CSV line, typically a string such as "No alarm" or an alarm name.
     * @return void
     */
    private function handleAlarm(array $info, mixed $value): void
    {
        if ($value !== 'No alarm') {
            $this->donneesJour['batterie']['nb_alarmes']++;
        }
    }

    /**
     * Generic helper that converts a power measurement (W) into an energy quantity (kWh)
     * and accumulates it via the supplied callback.
     *
     * The method calculates the average of the current and previous power values,
     * multiplies by the elapsed time in seconds, and divides by 3 600 000 to obtain
     * kilowatt‑hours. It guards against missing data or non‑positive time steps.
     *
     * @param float                 $currentPower      Current power reading (W).
     * @param DateTimeInterface     $timestamp         Timestamp of the current row.
     * @param float|null            $previousPower     Power value from the previous row; null if unavailable.
     * @param DateTimeInterface|null $previousTimestamp Previous timestamp; null if unavailable.
     * @param callable              $accumulator       Callback that receives the computed energy (kWh).
     * @return void
     */
    private function integrateAndAccumulate(float $currentPower, DateTimeInterface $timestamp, ?float $previousPower, ?DateTimeInterface $previousTimestamp, callable $accumulator): void
    {
        if ($previousPower === null || $previousTimestamp === null) {
            return;
        }

        $seconds = $timestamp->getTimestamp() - $previousTimestamp->getTimestamp();
        if ($seconds <= 0) {
            return; // safety guard – should never happen with a correct CSV
        }

        $avg   = ($currentPower + $previousPower) / 2;
        $energy = ($avg * $seconds) / 3600000; // kWh

        // callback lets the caller decide where to put the value
        ($accumulator)($energy);
    }

    /**
     * Persists a `Jour` entity for the previously processed day.
     *
     * The method performs the following steps:
     * 1. Parses `$this->previousDate` into a `DateTime` instance.
     * 2. Attempts to load an existing `Jour` record for that date via DQL.
     * 3. If none exists, creates a new entity and sets its date.
     * 4. Populates the entity with all aggregated values stored in `$this->donneesJour`, converting numeric fields to strings where required by the entity setters.
     * 5. Calls `EntityManagerInterface::persist()` followed by `flush()`.
     *
     * Side effects: writes or updates a record in the database and logs
     * whether the day was new or existing.
     *
     * @return void
     */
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

        $jour->setNbAlarmes($this->donneesJour['batterie']['nb_alarmes']);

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
