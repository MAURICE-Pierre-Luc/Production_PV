<?php
// tests/Service/VictronCsvProcessorTest.php

namespace App\Tests\Service;

use PHPUnit\Framework\TestCase;
use App\Service\VictronCsvProcessor;
use Symfony\Component\HttpKernel\KernelInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\DBAL\Types\Types;


use App\Repository\ImportRepository;
use App\Repository\GrilleTarifaireRepository;
use App\Repository\JourRepository;

use App\Entity\Jour;

use App\Enum\TypeHoraire;
use App\Enum\CouleurJour;

use ReflectionMethod;
use ReflectionProperty;

use DateTime;
use DateTimeZone;


require_once __DIR__ . '/file_get_contents_stub.php';


class VictronCsvProcessorTest extends TestCase
{

    // Instancie un VictronCsvProcessor avec des mocks pour toutes les dépendances.
    private function createProcessor(): VictronCsvProcessor
    {
        $importRepo = $this->createMock(ImportRepository::class);
        $kernel = $this->createMock(KernelInterface::class);
        // Le répertoire du projet n’est pas utilisé ici, on le stubpe simplement.
        $kernel->method('getProjectDir')->willReturn('/tmp/project');

        $grilleRepo = $this->createMock(GrilleTarifaireRepository::class);
        $jourRepo = $this->createMock(JourRepository::class);
        $entityManager = $this->createMock(EntityManagerInterface::class);

        return new VictronCsvProcessor(
            $importRepo,
            $kernel,
            $grilleRepo,
            $jourRepo,
            $entityManager
        );
    }

    public function testResetDonnesJourReturnsInitialValues(): void
    {
        // 1 Instanciation du service
        $processor = $this->createProcessor();

        // 2 Accès à la méthode privée via Reflection
        $method = new ReflectionMethod(VictronCsvProcessor::class, 'resetDonnesJour');
        $method->setAccessible(true);

        // 3 Appel de la méthode et récupération du tableau
        $actual = $method->invoke($processor);

        // 4 Valeur attendue (identique à celle définie dans resetDonnesJour())
        $expected = [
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

        // 5 Assertion stricte (type + ordre)
        $this->assertSame($expected, $actual);
    }

    public function testResetEtatResetsAllStateProperties(): void
    {
        $processor = $this->createProcessor();

        // 1. Remplir les propriétés avec des valeurs « non‑défaut »
        $propsToSet = [
            'previousDate' => '2023-01-01',
            'currentHourtype' => TypeHoraire::HC,
            'puissanceAc' => 123.4,
            'puissanceDc' => 56.7,
            'previousValues' => ['foo' => 42],
            'previousPower' => ['import' => 100, 'consommation' => 200],
            'previousTimestampImport' => new DateTime('2023-01-01 10:00'),
            'previousTimestampConsommation' =>
            new DateTime('2023-01-01 11:00'),
            'dateDebut' => new DateTime('2023-01-01 12:00'),
            'dateFin' => new DateTime('2023-01-01 13:00'),
        ];

        foreach ($propsToSet as $name => $value) {
            $prop = new ReflectionProperty(VictronCsvProcessor::class, $name);
            $prop->setAccessible(true);
            $prop->setValue($processor, $value);
        }

        // 2. Appel de resetEtat
        $method = new ReflectionMethod(VictronCsvProcessor::class, 'resetEtat');
        $method->setAccessible(true);
        $method->invoke($processor);

        // 3. Vérifications – chaque champ doit être à sa valeur par défaut
        foreach (
            [
                'previousDate',
                'currentHourtype',
                'puissanceAc',
                'puissanceDc',
                'previousTimestampImport',
                'previousTimestampConsommation',
                'dateDebut',
                'dateFin',
            ] as $name
        ) {
            $this->assertNull(
                (new ReflectionProperty(VictronCsvProcessor::class, $name))
                    ->getValue($processor),
                sprintf('Property %s should be null after resetEtat', $name)
            );
        }

        // previousValues vide
        $this->assertSame([], (new ReflectionProperty(VictronCsvProcessor::class, 'previousValues'))->getValue($processor));

        // previousPower à son état initial
        $expectedPreviousPower = ['import' => null, 'consommation' => null];
        $this->assertSame(
            $expectedPreviousPower,
            (new ReflectionProperty(VictronCsvProcessor::class, 'previousPower'))
                ->getValue($processor)
        );

        // fuseau reste inchangé (null dans notre cas)
        $this->assertNull((new ReflectionProperty(VictronCsvProcessor::class, 'fuseau'))->getValue($processor));

        // 4. donneesJour doit correspondre à resetDonnesJour()
        $resetMethod = new ReflectionMethod(VictronCsvProcessor::class, 'resetDonnesJour');
        $expectedDonnees = $resetMethod->invoke($processor);

        $donneesProp = new ReflectionProperty(VictronCsvProcessor::class, 'donneesJour');
        $actualDonnees = $donneesProp->getValue($processor);
        $this->assertSame($expectedDonnees, $actualDonnees);
    }

    public function testGetFilePathReturnsCorrectPath(): void
    {
        // 1 Instanciez le service (le mock du Kernel renvoie '/tmp/project')
        $processor = $this->createProcessor();

        // 2 Accès à la méthode privée via Reflection
        $method = new ReflectionMethod(VictronCsvProcessor::class, 'getFilePath');
        $method->setAccessible(true);

        // 3 Vérification – le chemin doit concaténer correctement
        $importId = 123;                                   // id arbitraire
        $expected = '/tmp/project/var/imports/' . $importId . '.csv';

        $this->assertSame($expected, $method->invoke($processor, $importId));
    }

    public function testGetJourTempoReturnsCorrectDay(): void
    {
        $processor = $this->createProcessor();

        // Accès à la méthode privée via Reflection
        $method = new ReflectionMethod(VictronCsvProcessor::class, 'getJourTempo');
        $method->setAccessible(true);

        // 1 Cas où l’heure est ≥ 06:00 → même jour
        $dtSameDay = new DateTime('2023-01-02 07:00', new \DateTimeZone('Europe/Paris'));
        $this->assertSame('2023-01-02', $method->invoke($processor, $dtSameDay), 'Hour >=6 should return the same calendar day');

        // 2 Cas où l’heure est < 06:00 → jour précédent
        $dtPrevDay = new DateTime('2023-01-02 03:30', new \DateTimeZone('Europe/Paris'));
        $this->assertSame('2023-01-01', $method->invoke($processor, $dtPrevDay), 'Hour <6 should return the previous calendar day');

        //3 Cas frontière à exactement 06:00 → même jour
        $dtBoundary = new DateTime('2023-01-02 06:00', new \DateTimeZone('Europe/Paris'));
        $this->assertSame('2023-01-02', $method->invoke($processor, $dtBoundary), 'Hour exactly 06:00 should return the same calendar day');
    }

    public function testExtractDateTimeParsesValidTimestampAndHandlesEdgeCases(): void
    {
        $processor = $this->createProcessor();

        // Accès à la méthode privée via Reflection
        $method = new ReflectionMethod(VictronCsvProcessor::class, 'extractDateTime');
        $method->setAccessible(true);

        // 1 Valeur valide – fuseau doit être défini (Europe/Paris)
        $ligneValid = ['2023-01-02 15:30:00'];
        $result = $method->invoke($processor, $ligneValid, 0);

        $this->assertInstanceOf(DateTime::class, $result);
        $this->assertEquals('Europe/Paris', $result->getTimezone()->getName());

        // Vérifier que le fuseau a bien été créé
        $fuseauProp = new ReflectionProperty(VictronCsvProcessor::class, 'fuseau');
        $fuseauProp->setAccessible(true);
        $this->assertInstanceOf(\DateTimeZone::class, $fuseauProp->getValue($processor));
        $this->assertEquals('Europe/Paris', $fuseauProp->getValue($processor)->getName());

        // 2 Index manquant – retourne null
        $ligneMissing = [];
        $this->assertNull($method->invoke($processor, $ligneMissing, 0));

        // 3 Chaîne vide – retourne null
        $ligneEmpty = [''];
        $this->assertNull($method->invoke($processor, $ligneEmpty, 0));

        // 4 Format incorrect – retourne null
        $ligneWrong = ['2023/01/02 15:30']; // format Y-m-d H:i:s attendu
        $this->assertNull($method->invoke($processor, $ligneWrong, 0));

        // 5 Fuseau déjà défini – la méthode ne doit pas le réinitialiser
        $fuseauProp->setValue($processor, new \DateTimeZone('UTC'));
        $result2 = $method->invoke($processor, ['2023-01-02 15:30:00'], 0);
        $this->assertEquals('UTC', $result2->getTimezone()->getName());
    }

    // Vérifie que getColonnesIndex retourne les colonnes correspondant aux paires source/mesure exactes.
    public function testGetColonnesIndexMatchesAllColumns(): void
    {
        $processor = $this->createProcessor();

        // Sources et mesures qui correspondent exactement à deux entrées de colonnesVoulues
        $sources = ['Solar Charger [279]', 'PV Inverter [20]'];
        $mesures = ['User yield', 'L1 Energy'];

        $method = new ReflectionMethod(VictronCsvProcessor::class, 'getColonnesIndex');
        $method->setAccessible(true);

        $result = $method->invoke($processor, $sources, $mesures);

        // Valeurs attendues (extraites de colonnesVoulues)
        $expectedColumn0 = [
            'source' => 'Solar Charger [279]',
            'mesure' => 'User yield',
            'cible' => 'energie_prod',
            'type' => 'kWh',
        ];
        $expectedColumn1 = [
            'source' => 'PV Inverter [20]',
            'mesure' => 'L1 Energy',
            'cible' => 'energie_prod',
            'type' => 'kWh',
        ];

        $this->assertSame(
            [$expectedColumn0, $expectedColumn1],
            array_values($result),
            'Les colonnes retournées doivent correspondre aux entrées attendues.'
        );

        // Vérification que les clés d’origine sont conservées
        $this->assertArrayHasKey(0, $result);
        $this->assertArrayHasKey(1, $result);
    }

    // Vérifie que les colonnes sans correspondance sont ignorées.
    public function testGetColonnesIndexIgnoresUnmatchedColumns(): void
    {
        $processor = $this->createProcessor();

        // Aucune des paires source/mesure ne correspond à colonnesVoulues
        $sources = ['Unknown Source', 'Another'];
        $mesures = ['Some Measure', 'Other'];

        $method = new ReflectionMethod(VictronCsvProcessor::class, 'getColonnesIndex');
        $method->setAccessible(true);

        $result = $method->invoke($processor, $sources, $mesures);
        $this->assertSame([], $result, 'Aucune colonne ne doit être retenue.');
    }

    // Vérifie que l’on ignore les espaces autour de source et mesure.
    public function testGetColonnesIndexTrimsWhitespace(): void
    {
        $processor = $this->createProcessor();

        // Ajout d’espaces avant/après source/mesure
        $sources = ['  Solar Charger [279]  ', 'PV Inverter [20]'];
        $mesures = ['User yield', '   L1 Energy   '];

        $method = new ReflectionMethod(VictronCsvProcessor::class, 'getColonnesIndex');
        $method->setAccessible(true);

        $result = $method->invoke($processor, $sources, $mesures);

        // Attendu : même résultat que dans testMatchesAllColumns
        $expectedColumn0 = [
            'source' => 'Solar Charger [279]',
            'mesure' => 'User yield',
            'cible' => 'energie_prod',
            'type' => 'kWh',
        ];
        $expectedColumn1 = [
            'source' => 'PV Inverter [20]',
            'mesure' => 'L1 Energy',
            'cible' => 'energie_prod',
            'type' => 'kWh',
        ];

        $this->assertSame(
            [$expectedColumn0, $expectedColumn1],
            array_values($result),
            'Les espaces doivent être ignorés lors de la correspondance.'
        );
    }

    // Vérifie que l’absence d’une mesure (index hors tableau) ne provoque pas d’exception et ne crée aucune entrée.
    public function testGetColonnesIndexHandlesMissingMesure(): void
    {
        $processor = $this->createProcessor();

        // Troisième source sans mesure correspondante
        $sources = ['Solar Charger [279]', 'PV Inverter [20]', 'Unmatched Source'];
        $mesures = ['User yield', 'L1 Energy']; // index 2 absent

        $method = new ReflectionMethod(VictronCsvProcessor::class, 'getColonnesIndex');
        $method->setAccessible(true);

        $result = $method->invoke($processor, $sources, $mesures);

        // Seules les deux premières paires doivent être retenues
        $expectedColumn0 = [
            'source' => 'Solar Charger [279]',
            'mesure' => 'User yield',
            'cible' => 'energie_prod',
            'type' => 'kWh',
        ];
        $expectedColumn1 = [
            'source' => 'PV Inverter [20]',
            'mesure' => 'L1 Energy',
            'cible' => 'energie_prod',
            'type' => 'kWh',
        ];

        $this->assertSame(
            [$expectedColumn0, $expectedColumn1],
            array_values($result),
            'Les colonnes sans mesure correspondante doivent être ignorées.'
        );
    }


    // Vérifie que l’heure se trouve dans la première plage et renvoie le bon type.
    public function testGetHourTypeMatchesFirstPlage(): void
    {
        $processor = $this->createProcessor();

        $plages = [
            ['deb' => new \DateTimeImmutable('2023-01-02 06:00'), 'fin' => new \DateTimeImmutable('2023-01-02 18:00'), 'type' => TypeHoraire::HC],
            ['deb' => new \DateTimeImmutable('2023-01-02 18:00'), 'fin' => new \DateTimeImmutable('2023-01-03 06:00'), 'type' => TypeHoraire::HP],
        ];

        $method = new ReflectionMethod(VictronCsvProcessor::class, 'getHourType');
        $method->setAccessible(true);

        $this->assertSame(
            TypeHoraire::HC,
            $method->invoke($processor, $plages, '07:30'),
            'Should return HC for time within first plage'
        );
    }

    // Vérifie que l’heure égale le début d’une seconde plage est bien prise en compte.
    public function testGetHourTypeMatchesSecondPlageWhenHourEqualsDeb(): void
    {
        $processor = $this->createProcessor();

        $plages = [
            ['deb' => new \DateTimeImmutable('2023-01-02 06:00:00'), 'fin' => new \DateTimeImmutable('2023-01-02 18:00:00'), 'type' => TypeHoraire::HC],
            ['deb' => new \DateTimeImmutable('2023-01-02 18:00:00'), 'fin' => new \DateTimeImmutable('2023-01-03 06:00:00'), 'type' => TypeHoraire::HP],
        ];

        $method = new ReflectionMethod(VictronCsvProcessor::class, 'getHourType');
        $method->setAccessible(true);

        $this->assertSame(
            TypeHoraire::HP,
            $method->invoke($processor, $plages, '18:00:00'),
            'Should return HP when hour equals deb of second plage'
        );
    }

    // Vérifie le traitement spécial de la fin à 24 h (midnight) et l’inclusion d’une heure proche du midnight.
    public function testGetHourTypeHandlesMidnightFinConversion(): void
    {
        $processor = $this->createProcessor();

        // Plage allant jusqu’à minuit (00:00 → 24:00 dans le code)
        $plages = [
            ['deb' => new \DateTimeImmutable('2023-01-02 06:00'), 'fin' => new \DateTimeImmutable('2023-01-03 00:00'), 'type' => TypeHoraire::HC],
        ];

        $method = new ReflectionMethod(VictronCsvProcessor::class, 'getHourType');
        $method->setAccessible(true);

        // Heure juste avant minuit : doit correspondre à la plage
        $this->assertSame(
            TypeHoraire::HC,
            $method->invoke($processor, $plages, '23:59'),
            'Should return HC for hour 23:59 when fin is midnight'
        );

        // Heure à minuit (00:00) : hors plage → HP par défaut
        $this->assertSame(
            TypeHoraire::HP,
            $method->invoke($processor, $plages, '00:00'),
            'Should return HP for hour 00:00 outside plage'
        );
    }

    // Vérifie que la méthode renvoie le type par défaut (HP) lorsqu’aucune plage ne correspond.
    public function testGetHourTypeReturnsHPWhenNoMatch(): void
    {
        $processor = $this->createProcessor();

        $plages = [
            ['deb' => new \DateTimeImmutable('2023-01-02 06:00'), 'fin' => new \DateTimeImmutable('2023-01-02 18:00'), 'type' => TypeHoraire::HC],
        ];

        $method = new ReflectionMethod(VictronCsvProcessor::class, 'getHourType');
        $method->setAccessible(true);

        // Avant le début de la plage
        $this->assertSame(
            TypeHoraire::HP,
            $method->invoke($processor, $plages, '05:59'),
            'Should return HP when hour is before first plage'
        );

        // À l’instant exact du fin de la plage (non inclus)
        $this->assertSame(
            TypeHoraire::HC,
            $method->invoke($processor, $plages, '18:00'),
            'Should return HC when hour equals fin of last plage but not inside any plage'
        );
    }

    //Test que l’algorithme d’intégration kWh fonctionne correctement.
    public function testIntegrateAndAccumulateAddsEnergyCorrectly(): void
    {
        $processor = $this->createProcessor();

        // Timestamps
        $previousTimestamp = new DateTime('2023-01-02 10:00', new \DateTimeZone('Europe/Paris'));
        $currentTimestamp = new DateTime('2023-01-02 10:30', new \DateTimeZone('Europe/Paris'));

        // Accumulateur
        $energyAccumulated = 0.0;
        $accumulator = function (float $energy) use (&$energyAccumulated) {
            $energyAccumulated += $energy;
        };

        $method = new ReflectionMethod(VictronCsvProcessor::class, 'integrateAndAccumulate');
        $method->setAccessible(true);

        // 2000 W à 10:30, 1000 W à 10:00 → moyenne 1500 W sur 1800 s
        $method->invoke(
            $processor,
            2000.0,                // currentPower
            $currentTimestamp,     // timestamp
            1000.0,                // previousPower
            $previousTimestamp,    // previousTimestamp
            $accumulator           // callback
        );

        $this->assertEqualsWithDelta(0.75, $energyAccumulated, 1e-6);
    }

    // L’appel doit être ignoré si le précédent power est null.
    public function testIntegrateAndAccumulateDoesNothingWhenPreviousNull(): void
    {
        $processor = $this->createProcessor();

        $currentTimestamp = new DateTime('2023-01-02 10:30', new \DateTimeZone('Europe/Paris'));
        $previousTimestamp = new DateTime('2023-01-02 10:00', new \DateTimeZone('Europe/Paris'));

        $called = false;
        $accumulator = function (float $energy) use (&$called): void {
            $called = true;
        };

        $method = new ReflectionMethod(VictronCsvProcessor::class, 'integrateAndAccumulate');
        $method->setAccessible(true);

        // previousPower null → aucune accumulation
        $method->invoke(
            $processor,
            2000.0,
            $currentTimestamp,
            null,                  // previousPower
            $previousTimestamp,
            $accumulator
        );

        $this->assertFalse($called);
    }

    // L’appel doit être ignoré si le nombre de secondes est ≤ 0.
    public function testIntegrateAndAccumulateDoesNothingWhenSecondsNonPositive(): void
    {
        $processor = $this->createProcessor();

        $previousTimestamp = new DateTime('2023-01-02 10:00', new \DateTimeZone('Europe/Paris'));
        // même instant pour le second timestamp → 0 s de différence
        $currentTimestamp = clone $previousTimestamp;

        $called = false;
        $accumulator = function (float $energy) use (&$called): void {
            $called = true;
        };

        $method = new ReflectionMethod(VictronCsvProcessor::class, 'integrateAndAccumulate');
        $method->setAccessible(true);

        // previousPower non‑null mais seconds == 0 → aucune accumulation
        $method->invoke(
            $processor,
            2000.0,
            $currentTimestamp,
            1000.0,
            $previousTimestamp,
            $accumulator
        );

        $this->assertFalse($called);
    }

    // L’appel doit être ignoré si la différence de temps est négative.
    public function testIntegrateAndAccumulateIgnoresNegativeTimeDifference(): void
    {
        $processor = $this->createProcessor();

        // currentTimestamp avant previousTimestamp → seconds < 0
        $previousTimestamp = new DateTime('2023-01-02 10:30', new \DateTimeZone('Europe/Paris'));
        $currentTimestamp = new DateTime('2023-01-02 10:00', new \DateTimeZone('Europe/Paris'));

        $called = false;
        $accumulator = function (float $energy) use (&$called): void {
            $called = true;
        };

        $method = new ReflectionMethod(VictronCsvProcessor::class, 'integrateAndAccumulate');
        $method->setAccessible(true);

        // previousPower non‑null mais seconds < 0 → aucune accumulation
        $method->invoke(
            $processor,
            2000.0,
            $currentTimestamp,
            1000.0,
            $previousTimestamp,
            $accumulator
        );

        $this->assertFalse($called);
    }

    // Initialise le tableau $donneesJour d’un processeur avec la valeur retournée par resetDonnesJour().
    private function setInitialDonnees(VictronCsvProcessor $processor): void
    {
        // Méthode privée resetDonnesJour()
        $resetMethod = new ReflectionMethod(VictronCsvProcessor::class, 'resetDonnesJour');
        $resetMethod->setAccessible(true);

        // Propriété privée donneesJour
        $donneesProp = new ReflectionProperty(VictronCsvProcessor::class, 'donneesJour');
        $donneesProp->setAccessible(true);
        $donneesProp->setValue($processor, $resetMethod->invoke($processor));
    }

    // 1 Test du calcul de production (HC)
    public function testHandleKwhProductionAddsCorrectlyForHC(): void
    {
        $processor = $this->createProcessor();

        // Définir l’heure courante comme HC
        $hourProp = new ReflectionProperty(VictronCsvProcessor::class, 'currentHourtype');
        $hourProp->setAccessible(true);
        $hourProp->setValue($processor, TypeHoraire::HC);

        $this->setInitialDonnees($processor);

        // previousValues vide au départ
        $prevValProp = new ReflectionProperty(VictronCsvProcessor::class, 'previousValues');
        $prevValProp->setAccessible(true);
        $prevValProp->setValue($processor, []);

        $method = new ReflectionMethod(VictronCsvProcessor::class, 'handleKwh');
        $method->setAccessible(true);

        // Première lecture : aucune différence → pas d’ajout
        $infoProd = [
            'source' => 'Solar Charger [279]',
            'mesure' => 'User yield',
            'cible' => 'energie_prod',
            'type' => 'kWh',
        ];
        $method->invoke($processor, $infoProd, 100.0);

        // Vérifier que la valeur précédente est mémorisée
        $this->assertSame(['Solar Charger [279]' => 100.0], $prevValProp->getValue($processor));

        // Données ne changent pas
        $donneesProp = new ReflectionProperty(VictronCsvProcessor::class, 'donneesJour');
        $donneesProp->setAccessible(true);
        $donnees = $donneesProp->getValue($processor);
        $this->assertEquals(0.0, $donnees['production']['energie_prod_hc']);
        $this->assertEquals(0.0, $donnees['production']['energie_prod_hp']);

        // Deuxième lecture : valeur augmentée → diff ajouté au bucket HC
        $method->invoke($processor, $infoProd, 150.0);
        $donnees = $donneesProp->getValue($processor);
        $this->assertEquals(50.0, $donnees['production']['energie_prod_hc']);
        $this->assertEquals(0.0, $donnees['production']['energie_prod_hp']);

        // Troisième lecture : valeur décroissante → pas d’ajout
        $method->invoke($processor, $infoProd, 140.0);
        $donnees = $donneesProp->getValue($processor);
        $this->assertEquals(50.0, $donnees['production']['energie_prod_hc']);
    }

    // 2 Test du calcul de production (HP)
    public function testHandleKwhProductionAddsCorrectlyForHP(): void
    {
        $processor = $this->createProcessor();

        // Définir l’heure courante comme HP
        $hourProp = new ReflectionProperty(VictronCsvProcessor::class, 'currentHourtype');
        $hourProp->setAccessible(true);
        $hourProp->setValue($processor, TypeHoraire::HP);

        $this->setInitialDonnees($processor);

        // previousValues vide au départ
        $prevValProp = new ReflectionProperty(VictronCsvProcessor::class, 'previousValues');
        $prevValProp->setAccessible(true);
        $prevValProp->setValue($processor, []);

        $method = new ReflectionMethod(VictronCsvProcessor::class, 'handleKwh');
        $method->setAccessible(true);

        // Première lecture
        $infoProd = [
            'source' => 'PV Inverter [20]',
            'mesure' => 'L1 Energy',
            'cible' => 'energie_prod',
            'type' => 'kWh',
        ];
        $method->invoke($processor, $infoProd, 200.0);

        // Deuxième lecture : diff ajouté au bucket HP
        $method->invoke($processor, $infoProd, 260.0);
        $donneesProp = new ReflectionProperty(VictronCsvProcessor::class, 'donneesJour');
        $donneesProp->setAccessible(true);
        $donnees = $donneesProp->getValue($processor);
        $this->assertEquals(0.0, $donnees['production']['energie_prod_hc']);
        $this->assertEquals(60.0, $donnees['production']['energie_prod_hp']);

        // Troisième lecture : valeur décroissante → pas d’ajout
        $method->invoke($processor, $infoProd, 250.0);
        $donnees = $donneesProp->getValue($processor);
        $this->assertEquals(0.0, $donnees['production']['energie_prod_hc']);
        $this->assertEquals(60.0, $donnees['production']['energie_prod_hp']);
    }

    // 3 Test du calcul d’énergie EV (HC)
    public function testHandleKwhEVAddsCorrectlyForHC(): void
    {
        $processor = $this->createProcessor();

        // Heure courante : HC
        $hourProp = new ReflectionProperty(VictronCsvProcessor::class, 'currentHourtype');
        $hourProp->setAccessible(true);
        $hourProp->setValue($processor, TypeHoraire::HC);

        $this->setInitialDonnees($processor);

        // previousValues vide (clé forward_energy)
        $prevValProp = new ReflectionProperty(VictronCsvProcessor::class, 'previousValues');
        $prevValProp->setAccessible(true);
        $prevValProp->setValue($processor, []);

        $method = new ReflectionMethod(VictronCsvProcessor::class, 'handleKwh');
        $method->setAccessible(true);

        // Première lecture
        $infoEv = [
            'source' => 'EV Charging Station [40]',
            'mesure' => 'Forward energy',
            'cible' => 'ev',
            'type' => 'kWh',
        ];
        $method->invoke($processor, $infoEv, 100.0);

        // Deuxième lecture : diff ajouté au bucket HP (car HC)
        $method->invoke($processor, $infoEv, 150.0);
        $donneesProp = new ReflectionProperty(VictronCsvProcessor::class, 'donneesJour');
        $donneesProp->setAccessible(true);
        $donnees = $donneesProp->getValue($processor);
        $this->assertEquals(50.0, $donnees['ve']['energie_hc']);
        $this->assertEquals(0.0, $donnees['ve']['energie_hp']);

        // Troisième lecture : valeur décroissante → pas d’ajout
        $method->invoke($processor, $infoEv, 140.0);
        $donnees = $donneesProp->getValue($processor);
        $this->assertEquals(50.0, $donnees['ve']['energie_hc']);
        $this->assertEquals(0.0, $donnees['ve']['energie_hp']);
    }

    // 4 Test du calcul d’énergie EV (HP)
    public function testHandleKwhEVAddsCorrectlyForHP(): void
    {
        $processor = $this->createProcessor();

        // Heure courante : HP
        $hourProp = new ReflectionProperty(VictronCsvProcessor::class, 'currentHourtype');
        $hourProp->setAccessible(true);
        $hourProp->setValue($processor, TypeHoraire::HP);

        $this->setInitialDonnees($processor);

        // previousValues vide (clé forward_energy)
        $prevValProp = new ReflectionProperty(VictronCsvProcessor::class, 'previousValues');
        $prevValProp->setAccessible(true);
        $prevValProp->setValue($processor, []);

        $method = new ReflectionMethod(VictronCsvProcessor::class, 'handleKwh');
        $method->setAccessible(true);

        // Première lecture
        $infoEv = [
            'source' => 'EV Charging Station [40]',
            'mesure' => 'Forward energy',
            'cible' => 'ev',
            'type' => 'kWh',
        ];
        $method->invoke($processor, $infoEv, 200.0);

        // Deuxième lecture : diff ajouté au bucket HC (car HP)
        $method->invoke($processor, $infoEv, 260.0);
        $donneesProp = new ReflectionProperty(VictronCsvProcessor::class, 'donneesJour');
        $donneesProp->setAccessible(true);
        $donnees = $donneesProp->getValue($processor);
        $this->assertEquals(0.0, $donnees['ve']['energie_hc']);
        $this->assertEquals(60.0, $donnees['ve']['energie_hp']);

        // Troisième lecture : valeur décroissante → pas d’ajout
        $method->invoke($processor, $infoEv, 250.0);
        $donnees = $donneesProp->getValue($processor);
        $this->assertEquals(0.0, $donnees['ve']['energie_hc']);
        $this->assertEquals(60.0, $donnees['ve']['energie_hp']);
    }

    // 1 Tests pour handleW – énergie importée (HC / HP)
    public function testHandleWImportEnergyAccumulationHC(): void
    {
        $processor = $this->createProcessor();

        // Réinitialiser l’état interne
        $resetMethod = new ReflectionMethod(VictronCsvProcessor::class, 'resetEtat');
        $resetMethod->setAccessible(true);
        $resetMethod->invoke($processor);

        // Mettre le type d’heure sur HC
        $hourProp = new ReflectionProperty(VictronCsvProcessor::class, 'currentHourtype');
        $hourProp->setAccessible(true);
        $hourProp->setValue($processor, TypeHoraire::HC);

        /* ------------------- Préparer les propriétés internes --------------- */
        // previousTimestampImport doit être un DateTime valide (on le fixe à t1)
        $prevTsImportProp = new ReflectionProperty(VictronCsvProcessor::class, 'previousTimestampImport');
        $prevTsImportProp->setAccessible(true);
        $t1 = new DateTime('2023-01-02 10:00', new DateTimeZone('Europe/Paris'));
        $prevTsImportProp->setValue($processor, $t1);

        // previousPower reste null (c’est ok)
        /* --------------------------------------------------------------------- */

        $infoImport = [
            'source' => 'System overview [0]',
            'mesure' => 'Grid L1',
            'cible' => 'puissance_importe',
            'type' => 'W',
        ];

        $handleMethod = new ReflectionMethod(VictronCsvProcessor::class, 'handleW');
        $handleMethod->setAccessible(true);

        $donneesProp = new ReflectionProperty(VictronCsvProcessor::class, 'donneesJour');
        $donneesProp->setAccessible(true);

        /* --------------------- Première ligne (pas d’accumulation) ------------- */
        $handleMethod->invoke($processor, $infoImport, 1000.0, $t1);
        $donnees = $donneesProp->getValue($processor);
        $this->assertEquals(0.0, $donnees['import']['energie_importe_hc']);
        /* --------------------------------------------------------------------- */

        /* ------------------- Deuxième ligne (avec accumulation) --------------- */
        $t2 = new DateTime('2023-01-02 10:30', new DateTimeZone('Europe/Paris'));
        $handleMethod->invoke($processor, $infoImport, 2000.0, $t2);
        $donnees = $donneesProp->getValue($processor);
        $this->assertEqualsWithDelta(0.75, $donnees['import']['energie_importe_hc'], 1e-6);
    }

    public function testHandleWImportEnergyAccumulationHP(): void
    {
        $processor = $this->createProcessor();

        // Réinitialiser l’état interne
        $resetMethod = new ReflectionMethod(VictronCsvProcessor::class, 'resetEtat');
        $resetMethod->setAccessible(true);
        $resetMethod->invoke($processor);

        // Mettre le type d’heure sur HP
        $hourProp = new ReflectionProperty(VictronCsvProcessor::class, 'currentHourtype');
        $hourProp->setAccessible(true);
        $hourProp->setValue($processor, TypeHoraire::HP);

        /* ------------------- Préparer les propriétés internes --------------- */
        $prevTsImportProp = new ReflectionProperty(VictronCsvProcessor::class, 'previousTimestampImport');
        $prevTsImportProp->setAccessible(true);
        $t1 = new DateTime('2023-01-02 10:00', new DateTimeZone('Europe/Paris'));
        $prevTsImportProp->setValue($processor, $t1);
        /* --------------------------------------------------------------------- */

        $infoImport = [
            'source' => 'System overview [0]',
            'mesure' => 'Grid L1',
            'cible' => 'puissance_importe',
            'type' => 'W',
        ];

        $handleMethod = new ReflectionMethod(VictronCsvProcessor::class, 'handleW');
        $handleMethod->setAccessible(true);

        $donneesProp = new ReflectionProperty(VictronCsvProcessor::class, 'donneesJour');
        $donneesProp->setAccessible(true);

        /* --------------------- Première ligne (pas d’accumulation) ------------- */
        $handleMethod->invoke($processor, $infoImport, 1000.0, $t1);
        $donnees = $donneesProp->getValue($processor);
        $this->assertEquals(0.0, $donnees['import']['energie_importe_hp']);
        /* --------------------------------------------------------------------- */

        /* ------------------- Deuxième ligne (avec accumulation) --------------- */
        $t2 = new DateTime('2023-01-02 10:30', new DateTimeZone('Europe/Paris'));
        $handleMethod->invoke($processor, $infoImport, 2000.0, $t2);
        $donnees = $donneesProp->getValue($processor);
        $this->assertEqualsWithDelta(0.75, $donnees['import']['energie_importe_hp'], 1e-6);
    }

    // 2 Tests pour handleW – énergie consommée (HC / HP)
    public function testHandleWConsumptionEnergyAccumulationHC(): void
    {
        $processor = $this->createProcessor();

        // Réinitialiser l’état interne
        $resetMethod = new ReflectionMethod(VictronCsvProcessor::class, 'resetEtat');
        $resetMethod->setAccessible(true);
        $resetMethod->invoke($processor);

        // Mettre le type d’heure sur HC
        $hourProp = new ReflectionProperty(VictronCsvProcessor::class, 'currentHourtype');
        $hourProp->setAccessible(true);
        $hourProp->setValue($processor, TypeHoraire::HC);

        /* ------------------- Préparer les propriétés internes --------------- */
        // previousTimestampConsommation doit être un DateTime valide
        $prevTsConsProp = new ReflectionProperty(VictronCsvProcessor::class, 'previousTimestampConsommation');
        $prevTsConsProp->setAccessible(true);
        $t1 = new DateTime('2023-01-02 10:00', new DateTimeZone('Europe/Paris'));
        $prevTsConsProp->setValue($processor, $t1);
        /* --------------------------------------------------------------------- */

        $infoConsommation = [
            'source' => 'System overview [0]',
            'mesure' => 'AC Consumption L1',
            'cible' => 'puissance_consomme',
            'type' => 'W',
        ];

        $handleMethod = new ReflectionMethod(VictronCsvProcessor::class, 'handleW');
        $handleMethod->setAccessible(true);

        $donneesProp = new ReflectionProperty(VictronCsvProcessor::class, 'donneesJour');
        $donneesProp->setAccessible(true);

        /* --------------------- Première ligne (pas d’accumulation) ------------- */
        $handleMethod->invoke($processor, $infoConsommation, 1500.0, $t1);
        $donnees = $donneesProp->getValue($processor);
        $this->assertEquals(0.0, $donnees['consommation']['energie_consommee_hc']);
        /* --------------------------------------------------------------------- */

        /* ------------------- Deuxième ligne (avec accumulation) --------------- */
        $t2 = new DateTime('2023-01-02 10:30', new DateTimeZone('Europe/Paris'));
        $handleMethod->invoke($processor, $infoConsommation, 2500.0, $t2);
        $donnees = $donneesProp->getValue($processor);
        $this->assertEqualsWithDelta(1.0, $donnees['consommation']['energie_consommee_hc'], 1e-6);
    }

    public function testHandleWConsumptionEnergyAccumulationHP(): void
    {
        $processor = $this->createProcessor();

        // Réinitialiser l’état interne
        $resetMethod = new ReflectionMethod(VictronCsvProcessor::class, 'resetEtat');
        $resetMethod->setAccessible(true);
        $resetMethod->invoke($processor);

        // Mettre le type d’heure sur HP
        $hourProp = new ReflectionProperty(VictronCsvProcessor::class, 'currentHourtype');
        $hourProp->setAccessible(true);
        $hourProp->setValue($processor, TypeHoraire::HP);

        /* ------------------- Préparer les propriétés internes --------------- */
        // previousTimestampConsommation doit être un DateTime valide
        $prevTsConsProp = new ReflectionProperty(VictronCsvProcessor::class, 'previousTimestampConsommation');
        $prevTsConsProp->setAccessible(true);
        $t1 = new DateTime('2023-01-02 10:00', new DateTimeZone('Europe/Paris'));
        $prevTsConsProp->setValue($processor, $t1);
        /* --------------------------------------------------------------------- */

        $infoConsommation = [
            'source' => 'System overview [0]',
            'mesure' => 'AC Consumption L1',
            'cible' => 'puissance_consomme',
            'type' => 'W',
        ];

        $handleMethod = new ReflectionMethod(VictronCsvProcessor::class, 'handleW');
        $handleMethod->setAccessible(true);

        $donneesProp = new ReflectionProperty(VictronCsvProcessor::class, 'donneesJour');
        $donneesProp->setAccessible(true);

        /* --------------------- Première ligne (pas d’accumulation) ------------- */
        $handleMethod->invoke($processor, $infoConsommation, 1500.0, $t1);
        $donnees = $donneesProp->getValue($processor);
        $this->assertEquals(0.0, $donnees['consommation']['energie_consommee_hp']);
        /* --------------------------------------------------------------------- */

        /* ------------------- Deuxième ligne (avec accumulation) --------------- */
        $t2 = new DateTime('2023-01-02 10:30', new \DateTimeZone('Europe/Paris'));
        $handleMethod->invoke($processor, $infoConsommation, 2500.0, $t2);
        $donnees = $donneesProp->getValue($processor);
        $this->assertEqualsWithDelta(1.0, $donnees['consommation']['energie_consommee_hp'], 1e-6);
    }

    // 3 Tests pour handleW – puissance de production (max & heure)
    public function testHandleWPuissanceProdUpdatesMaxAndTime(): void
    {
        $processor = $this->createProcessor();

        // Réinitialiser l’état interne
        $resetMethod = new ReflectionMethod(VictronCsvProcessor::class, 'resetEtat');
        $resetMethod->setAccessible(true);
        $resetMethod->invoke($processor);

        $handleMethod = new ReflectionMethod(VictronCsvProcessor::class, 'handleW');
        $handleMethod->setAccessible(true);

        $donneesProp = new ReflectionProperty(VictronCsvProcessor::class, 'donneesJour');
        $donneesProp->setAccessible(true);

        // Première ligne : AC‑coupled
        $infoProdAc = [
            'source' => 'System overview [0]',
            'mesure' => 'PV - AC-coupled on output L1',
            'cible' => 'puissance_prod',
            'type' => 'W',
        ];
        $t1 = new \DateTime('2023-01-02 10:00', new \DateTimeZone('Europe/Paris'));
        $handleMethod->invoke($processor, $infoProdAc, 500.0, $t1);

        // Deuxième ligne : DC‑coupled
        $infoProdDc = [
            'source' => 'System overview [0]',
            'mesure' => 'PV - DC-coupled',
            'cible' => 'puissance_prod',
            'type' => 'W',
        ];
        $t2 = new \DateTime('2023-01-02 10:05', new \DateTimeZone('Europe/Paris'));
        $handleMethod->invoke($processor, $infoProdDc, 700.0, $t2);

        // Vérification
        $donnees = $donneesProp->getValue($processor);
        $this->assertEquals(1200.0, $donnees['production']['puissance_max']);
        $this->assertEquals('10:05:00', $donnees['production']['heure_puissance_max']);
    }

    public function testHandleWPuissanceProdDoesNotUpdateIfLowerOrEqual(): void
    {
        $processor = $this->createProcessor();

        // Réinitialiser l’état interne
        $resetMethod = new ReflectionMethod(VictronCsvProcessor::class, 'resetEtat');
        $resetMethod->setAccessible(true);
        $resetMethod->invoke($processor);

        $handleMethod = new ReflectionMethod(VictronCsvProcessor::class, 'handleW');
        $handleMethod->setAccessible(true);

        $donneesProp = new ReflectionProperty(VictronCsvProcessor::class, 'donneesJour');
        $donneesProp->setAccessible(true);

        // Premier couple AC/DC (1200 W)
        $infoProdAc = [
            'source' => 'System overview [0]',
            'mesure' => 'PV - AC-coupled on output L1',
            'cible' => 'puissance_prod',
            'type' => 'W',
        ];
        $t1 = new DateTime('2023-01-02 10:00', new DateTimeZone('Europe/Paris'));
        $handleMethod->invoke($processor, $infoProdAc, 500.0, $t1);

        $infoProdDc = [
            'source' => 'System overview [0]',
            'mesure' => 'PV - DC-coupled',
            'cible' => 'puissance_prod',
            'type' => 'W',
        ];
        $t2 = new DateTime('2023-01-02 10:05', new DateTimeZone('Europe/Paris'));
        $handleMethod->invoke($processor, $infoProdDc, 700.0, $t2);

        // Deuxième couple AC/DC avec total inférieur (800 W)
        $t3 = new DateTime('2023-01-02 11:00', new DateTimeZone('Europe/Paris'));
        $handleMethod->invoke($processor, $infoProdAc, 400.0, $t3);
        $t4 = new DateTime('2023-01-02 11:05', new DateTimeZone('Europe/Paris'));
        $handleMethod->invoke($processor, $infoProdDc, 300.0, $t4);

        // Vérification : valeur maximale reste 1200 W et heure correspond à la première mise à jour
        $donnees = $donneesProp->getValue($processor);
        $this->assertEquals(1200.0, $donnees['production']['puissance_max']);
        $this->assertEquals('10:05:00', $donnees['production']['heure_puissance_max']);
    }

    // 4 Tests pour handleBattery – état batterie (SOC, SOH, température)
    public function testHandleBatteryStateOfChargeInitialValues(): void
    {
        $processor = $this->createProcessor();

        // Réinitialiser l’état interne (donneesJour devient le tableau vide)
        $resetMethod = new ReflectionMethod(VictronCsvProcessor::class, 'resetEtat');
        $resetMethod->setAccessible(true);
        $resetMethod->invoke($processor);

        // Méthode à tester
        $handleMethod = new ReflectionMethod(VictronCsvProcessor::class, 'handleBattery');
        $handleMethod->setAccessible(true);

        // Appel avec la première valeur de SOC
        $info = ['mesure' => 'State of charge'];
        $firstVal = 30.5;
        $handleMethod->invoke($processor, $info, $firstVal);

        // Vérification : soc_min et soc_max égaux à la valeur initiale,
        // les autres champs restent null/0
        $donneesProp = new ReflectionProperty(VictronCsvProcessor::class, 'donneesJour');
        $donneesProp->setAccessible(true);
        $donnees = $donneesProp->getValue($processor);

        $this->assertSame(30.5, $donnees['batterie']['soc_min']);
        $this->assertSame(30.5, $donnees['batterie']['soc_max']);
        $this->assertNull($donnees['batterie']['soh']);
        $this->assertNull($donnees['batterie']['temp_min']);
        $this->assertNull($donnees['batterie']['temp_max']);
    }

    /* -------------------------------------------------------------------------- */
    public function testHandleBatteryStateOfChargeUpdatesMinMax(): void
    {
        $processor = $this->createProcessor();

        // Réinitialiser l’état interne
        $resetMethod = new ReflectionMethod(VictronCsvProcessor::class, 'resetEtat');
        $resetMethod->setAccessible(true);
        $resetMethod->invoke($processor);

        $handleMethod = new ReflectionMethod(VictronCsvProcessor::class, 'handleBattery');
        $handleMethod->setAccessible(true);

        // 1 Valeur initiale (50 %) → soc_min=50, soc_max=50
        $info = ['mesure' => 'State of charge'];
        $handleMethod->invoke($processor, $info, 50.0);

        // 2 Valeur plus basse (30 %) → soc_min passe à 30, soc_max reste 50
        $handleMethod->invoke($processor, $info, 30.0);

        // 3 Valeur plus haute (70 %) → soc_max passe à 70, soc_min reste 30
        $handleMethod->invoke($processor, $info, 70.0);

        // Vérification finale
        $donneesProp = new ReflectionProperty(VictronCsvProcessor::class, 'donneesJour');
        $donneesProp->setAccessible(true);
        $donnees = $donneesProp->getValue($processor);

        $this->assertSame(30.0, $donnees['batterie']['soc_min']);
        $this->assertSame(70.0, $donnees['batterie']['soc_max']);
    }

    /* -------------------------------------------------------------------------- */
    public function testHandleBatteryStateOfHealth(): void
    {
        $processor = $this->createProcessor();

        // Réinitialiser l’état interne
        $resetMethod = new ReflectionMethod(VictronCsvProcessor::class, 'resetEtat');
        $resetMethod->setAccessible(true);
        $resetMethod->invoke($processor);

        $handleMethod = new ReflectionMethod(VictronCsvProcessor::class, 'handleBattery');
        $handleMethod->setAccessible(true);

        // Appel avec 90 % de santé
        $info = ['mesure' => 'State of health'];
        $handleMethod->invoke($processor, $info, 90.0);
        $donneesProp = new ReflectionProperty(VictronCsvProcessor::class, 'donneesJour');
        $donneesProp->setAccessible(true);
        $donnees = $donneesProp->getValue($processor);
        $this->assertSame(90.0, $donnees['batterie']['soh']);

        // Appel avec 85 % → valeur remplacée
        $handleMethod->invoke($processor, $info, 85.0);
        $donnees = $donneesProp->getValue($processor);
        $this->assertSame(85.0, $donnees['batterie']['soh']);
    }

    /* -------------------------------------------------------------------------- */
    public function testHandleBatteryTemperatureMinMax(): void
    {
        $processor = $this->createProcessor();

        // Réinitialiser l’état interne
        $resetMethod = new ReflectionMethod(VictronCsvProcessor::class, 'resetEtat');
        $resetMethod->setAccessible(true);
        $resetMethod->invoke($processor);

        $handleMethod = new ReflectionMethod(VictronCsvProcessor::class, 'handleBattery');
        $handleMethod->setAccessible(true);

        // 1 Valeur initiale (25 °C) → temp_min=25, temp_max=25
        $info = ['mesure' => 'Battery temperature'];
        $handleMethod->invoke($processor, $info, 25.0);

        // 2 Valeur plus basse (20 °C) → temp_min passe à 20, temp_max reste 25
        $handleMethod->invoke($processor, $info, 20.0);

        // 3 Valeur plus haute (30 °C) → temp_max passe à 30, temp_min reste 20
        $handleMethod->invoke($processor, $info, 30.0);

        // Vérification finale
        $donneesProp = new ReflectionProperty(VictronCsvProcessor::class, 'donneesJour');
        $donneesProp->setAccessible(true);
        $donnees = $donneesProp->getValue($processor);

        $this->assertSame(20.0, $donnees['batterie']['temp_min']);
        $this->assertSame(30.0, $donnees['batterie']['temp_max']);
    }

    /* -------------------------------------------------------------------------- */
    public function testHandleBatteryUnknownMeasureDoesNothing(): void
    {
        $processor = $this->createProcessor();

        // Réinitialiser l’état interne
        $resetMethod = new ReflectionMethod(VictronCsvProcessor::class, 'resetEtat');
        $resetMethod->setAccessible(true);
        $resetMethod->invoke($processor);

        /* ----------------- Initialisation des valeurs de batterie ----------------- */
        $initialDonnees = [
            'batterie' => [
                'soc_min' => 40.0,
                'soc_max' => 60.0,
                'soh' => 95.0,
                'temp_min' => 15.0,
                'temp_max' => 35.0,
            ],
        ];

        // Récupérer le tableau actuel (conserve toutes les catégories)
        $donneesProp = new ReflectionProperty(VictronCsvProcessor::class, 'donneesJour');
        $donneesProp->setAccessible(true);
        $currentDonnees = $donneesProp->getValue($processor);

        // Remplacer uniquement la partie batterie
        $currentDonnees['batterie'] = array_replace(
            $currentDonnees['batterie'],
            $initialDonnees['batterie']
        );
        $donneesProp->setValue($processor, $currentDonnees);
        /* -------------------------------------------------------------------------- */

        // Méthode à tester
        $handleMethod = new ReflectionMethod(VictronCsvProcessor::class, 'handleBattery');
        $handleMethod->setAccessible(true);

        // Appel avec une mesure inconnue
        $info = ['mesure' => 'Unknown metric'];
        $handleMethod->invoke($processor, $info, 42.0);

        /* ----------------- Vérification que rien n’a changé --------------------- */
        $donnees = $donneesProp->getValue($processor);
        $this->assertSame(40.0, $donnees['batterie']['soc_min']);
        $this->assertSame(60.0, $donnees['batterie']['soc_max']);
        $this->assertSame(95.0, $donnees['batterie']['soh']);
        $this->assertSame(15.0, $donnees['batterie']['temp_min']);
        $this->assertSame(35.0, $donnees['batterie']['temp_max']);
    }

    // 6 Tests pour handleAlarm – compteur d’alarmes
    public function testHandleAlarmIncrementsNbAlarmesWhenActive(): void
    {
        $processor = $this->createProcessor();

        // Réinitialiser l’état interne (donneesJour devient le tableau vide)
        $resetMethod = new ReflectionMethod(VictronCsvProcessor::class, 'resetEtat');
        $resetMethod->setAccessible(true);
        $resetMethod->invoke($processor);

        // Méthode à tester
        $handleMethod = new ReflectionMethod(VictronCsvProcessor::class, 'handleAlarm');
        $handleMethod->setAccessible(true);

        $donneesProp = new ReflectionProperty(VictronCsvProcessor::class, 'donneesJour');
        $donneesProp->setAccessible(true);

        // 1 Appel avec une alarme active (ex. “Low voltage alarm”)
        $handleMethod->invoke($processor, ['mesure' => 'Low voltage alarm'], 'Low voltage alarm');

        // Vérification : nb_alarmes passe de 0 à 1
        $donnees = $donneesProp->getValue($processor);
        $this->assertSame(1, $donnees['batterie']['nb_alarmes']);

        // 2 Appel avec une autre alarme active
        $handleMethod->invoke($processor, ['mesure' => 'High charge current alarm'], 'High charge current alarm');

        // Vérification : nb_alarmes passe à 2
        $donnees = $donneesProp->getValue($processor);
        $this->assertSame(2, $donnees['batterie']['nb_alarmes']);
    }

    /* -------------------------------------------------------------------------- */
    public function testHandleAlarmDoesNotIncrementWhenNoAlarm(): void
    {
        $processor = $this->createProcessor();

        // Réinitialiser l’état interne
        $resetMethod = new ReflectionMethod(VictronCsvProcessor::class, 'resetEtat');
        $resetMethod->setAccessible(true);
        $resetMethod->invoke($processor);

        // Méthode à tester
        $handleMethod = new ReflectionMethod(VictronCsvProcessor::class, 'handleAlarm');
        $handleMethod->setAccessible(true);

        $donneesProp = new ReflectionProperty(VictronCsvProcessor::class, 'donneesJour');
        $donneesProp->setAccessible(true);

        // Appel avec la valeur “No alarm” → aucun incrément
        $handleMethod->invoke($processor, ['mesure' => 'Low voltage alarm'], 'No alarm');

        // Vérification : nb_alarmes reste à 0
        $donnees = $donneesProp->getValue($processor);
        $this->assertSame(0, $donnees['batterie']['nb_alarmes']);
    }

    // 7 Tests pour getTempoColor – couleur de la journée
    /**
     * Ajoute (ou remplace) une réponse simulée pour l’URL donnée.
     *
     * @param string $url      L’URL à stubber.
     * @param mixed  $response La valeur qui doit être retournée par file_get_contents().
     */
    private function setStubResponse(string $url, $response): void
    {
        if (!isset($GLOBALS['victronCsvProcessorTestStubResponses'])) {
            $GLOBALS['victronCsvProcessorTestStubResponses'] = [];
        }

        // Ajoute la nouvelle réponse sans effacer les précédentes.
        $GLOBALS['victronCsvProcessorTestStubResponses'][$url] = $response;
    }

    public function testGetTempoColorReturnsBleuWhenCodeJourIs1(): void
    {
        $processor = $this->createProcessor();

        $date  = new \DateTimeImmutable('2023-01-02');
        $url   = 'https://www.api-couleur-tempo.fr/api/jourTempo/' . $date->format('Y-m-d');

        // Stub → codeJour = 1
        $this->setStubResponse($url, '{"codeJour":1}');

        // Méthode privée via Reflection
        $method = new ReflectionMethod(VictronCsvProcessor::class, 'getTempoColor');
        $method->setAccessible(true);

        $result = $method->invoke($processor, $date);
        $this->assertSame(CouleurJour::BLEU, $result);
    }

    public function testGetTempoColorReturnsBlancWhenCodeJourIs2(): void
    {
        $processor = $this->createProcessor();

        $date  = new \DateTimeImmutable('2023-01-02');
        $url   = 'https://www.api-couleur-tempo.fr/api/jourTempo/' . $date->format('Y-m-d');

        // Stub → codeJour = 2
        $this->setStubResponse($url, '{"codeJour":2}');

        $method = new ReflectionMethod(VictronCsvProcessor::class, 'getTempoColor');
        $method->setAccessible(true);

        $result = $method->invoke($processor, $date);
        $this->assertSame(CouleurJour::BLANC, $result);
    }

    public function testGetTempoColorReturnsRougeWhenCodeJourIs3(): void
    {
        $processor = $this->createProcessor();

        $date  = new \DateTimeImmutable('2023-01-02');
        $url   = 'https://www.api-couleur-tempo.fr/api/jourTempo/' . $date->format('Y-m-d');

        // Stub → codeJour = 3
        $this->setStubResponse($url, '{"codeJour":3}');

        $method = new ReflectionMethod(VictronCsvProcessor::class, 'getTempoColor');
        $method->setAccessible(true);

        $result = $method->invoke($processor, $date);
        $this->assertSame(CouleurJour::ROUGE, $result);
    }

    public function testGetTempoColorReturnsInconnuForUnknownCodeJour(): void
    {
        $processor = $this->createProcessor();

        $date  = new \DateTimeImmutable('2023-01-02');
        $url   = 'https://www.api-couleur-tempo.fr/api/jourTempo/' . $date->format('Y-m-d');

        // Stub → codeJour = 4 (non défini)
        $this->setStubResponse($url, '{"codeJour":4}');

        $method = new ReflectionMethod(VictronCsvProcessor::class, 'getTempoColor');
        $method->setAccessible(true);

        $result = $method->invoke($processor, $date);
        $this->assertSame(CouleurJour::INCONNU, $result);
    }

    public function testGetTempoColorReturnsInconnuWhenFileGetContentsFails(): void
    {
        $processor = $this->createProcessor();

        $date  = new \DateTimeImmutable('2023-01-02');
        $url   = 'https://www.api-couleur-tempo.fr/api/jourTempo/' . $date->format('Y-m-d');

        // Stub → file_get_contents() retourne false
        $this->setStubResponse($url, false);

        $method = new ReflectionMethod(VictronCsvProcessor::class, 'getTempoColor');
        $method->setAccessible(true);

        $result = $method->invoke($processor, $date);
        $this->assertSame(CouleurJour::INCONNU, $result);
    }

    public function testGetTempoColorReturnsInconnuWhenInvalidJson(): void
    {
        $processor = $this->createProcessor();

        $date  = new \DateTimeImmutable('2023-01-02');
        $url   = 'https://www.api-couleur-tempo.fr/api/jourTempo/' . $date->format('Y-m-d');

        // Stub → JSON invalide
        $this->setStubResponse($url, 'invalid-json');

        $method = new ReflectionMethod(VictronCsvProcessor::class, 'getTempoColor');
        $method->setAccessible(true);

        $result = $method->invoke($processor, $date);
        $this->assertSame(CouleurJour::INCONNU, $result);
    }

    // Vérifie que handleColumn dispatche correctement vers handleKwh et que les valeurs numériques (sous forme de chaînes) sont bien castées en float.
    public function testHandleColumnDispatchesToHandleKwh(): void
    {
        $processor = $this->createProcessor();

        // Initialisation : heure HC, donneesJour réinitialisées, previousValues vide
        $hourProp   = new ReflectionProperty(VictronCsvProcessor::class, 'currentHourtype');
        $hourProp->setAccessible(true);
        $hourProp->setValue($processor, TypeHoraire::HC);

        $this->setInitialDonnees($processor);

        $prevValProp = new ReflectionProperty(VictronCsvProcessor::class, 'previousValues');
        $prevValProp->setAccessible(true);
        $prevValProp->setValue($processor, []);

        // Méthode à tester
        $method = new ReflectionMethod(VictronCsvProcessor::class, 'handleColumn');
        $method->setAccessible(true);

        // Infos colonne « energie_prod » (kWh)
        $colonneInfo = [
            'source' => 'Solar Charger [279]',
            'mesure' => 'User yield',
            'cible'  => 'energie_prod',
            'type'   => 'kWh',
        ];

        // Première lecture – valeur « 100 » (chaine numérique)
        $t1 = new DateTime('2023-01-02 10:00', new DateTimeZone('Europe/Paris'));
        $method->invoke($processor, $colonneInfo, "100", $t1);

        // Deuxième lecture – valeur « 150 » (chaine numérique)
        $t2 = new DateTime('2023-01-02 11:00', new DateTimeZone('Europe/Paris'));
        $method->invoke($processor, $colonneInfo, "150", $t2);

        // Après la seconde lecture : diff = 50 kWh → bucket HC
        $donneesProp = new ReflectionProperty(VictronCsvProcessor::class, 'donneesJour');
        $donneesProp->setAccessible(true);
        $donnees = $donneesProp->getValue($processor);

        $this->assertEquals(50.0, $donnees['production']['energie_prod_hc']);
    }

    // Vérifie que handleColumn dispatche correctement vers handleW pour l’énergie importée (HC) et que le calcul d’énergie est correct.
    public function testHandleColumnDispatchesToHandleWImportEnergyAccumulation(): void
    {
        $processor = $this->createProcessor();

        // Initialisation : heure HC, donneesJour réinitialisées
        $hourProp   = new ReflectionProperty(VictronCsvProcessor::class, 'currentHourtype');
        $hourProp->setAccessible(true);
        $hourProp->setValue($processor, TypeHoraire::HC);

        $this->setInitialDonnees($processor);

        // Préparer les propriétés internes de l’agrégation W
        $prevTsImportProp = new ReflectionProperty(VictronCsvProcessor::class, 'previousTimestampImport');
        $prevTsImportProp->setAccessible(true);
        $t1 = new DateTime('2023-01-02 10:00', new DateTimeZone('Europe/Paris'));
        $prevTsImportProp->setValue($processor, $t1);

        // Méthode à tester
        $method = new ReflectionMethod(VictronCsvProcessor::class, 'handleColumn');
        $method->setAccessible(true);

        // Infos colonne « puissance_importe » (W)
        $colonneInfo = [
            'source' => 'System overview [0]',
            'mesure' => 'Grid L1',
            'cible'  => 'puissance_importe',
            'type'   => 'W',
        ];

        // Première ligne – valeur « 1000 » (chaine numérique)
        $method->invoke($processor, $colonneInfo, "1000", $t1);

        // Deuxième ligne – valeur « 2000 » (chaine numérique) à 10:30
        $t2 = new DateTime('2023-01-02 10:30', new DateTimeZone('Europe/Paris'));
        $method->invoke($processor, $colonneInfo, "2000", $t2);

        // Vérification : énergie importée HC ≈ 0.75 kWh
        $donneesProp = new ReflectionProperty(VictronCsvProcessor::class, 'donneesJour');
        $donneesProp->setAccessible(true);
        $donnees = $donneesProp->getValue($processor);

        $this->assertEqualsWithDelta(0.75, $donnees['import']['energie_importe_hc'], 1e-6);
    }

    // Vérifie que handleColumn dispatche correctement vers handleBattery pour les mesures de type « % » ou « C », et que la conversion numérique fonctionne.
    public function testHandleColumnHandlesBatteryWithNumericAndNonNumericValues(): void
    {
        $processor = $this->createProcessor();

        // Initialisation : heure HC (non utilisée ici), donneesJour réinitialisées
        $hourProp   = new ReflectionProperty(VictronCsvProcessor::class, 'currentHourtype');
        $hourProp->setAccessible(true);
        $hourProp->setValue($processor, TypeHoraire::HC);

        $this->setInitialDonnees($processor);

        // Méthode à tester
        $method = new ReflectionMethod(VictronCsvProcessor::class, 'handleColumn');
        $method->setAccessible(true);

        // Infos colonne « State of charge » (SOC) – type %
        $colonneInfoSoc = [
            'source' => 'Battery Monitor [512]',
            'mesure' => 'State of charge',
            'cible'  => 'batterie',
            'type'   => '%',
        ];

        // Première lecture : valeur « 70 % » (chaine numérique)
        $t = new DateTime('2023-01-02 10:00', new DateTimeZone('Europe/Paris'));
        $method->invoke($processor, $colonneInfoSoc, "70", $t);

        // Vérification : soc_min et soc_max égaux à 70
        $donneesProp = new ReflectionProperty(VictronCsvProcessor::class, 'donneesJour');
        $donneesProp->setAccessible(true);
        $donnees = $donneesProp->getValue($processor);
        $this->assertSame(70.0, $donnees['batterie']['soc_min']);
        $this->assertSame(70.0, $donnees['batterie']['soc_max']);

        // Deuxième lecture : valeur non‑numérique « abc » → pas de mise à jour
        $method->invoke($processor, $colonneInfoSoc, "abc", $t);

        // Les valeurs SOC restent inchangées
        $donnees = $donneesProp->getValue($processor);
        $this->assertSame(70.0, $donnees['batterie']['soc_min']);
        $this->assertSame(70.0, $donnees['batterie']['soc_max']);
    }

    // Vérifie que handleColumn dispatche correctement vers handleAlarm et que le compteur d’alarmes est incrémenté uniquement lorsqu’une alarme est active.
    public function testHandleColumnDispatchesToHandleAlarm(): void
    {
        $processor = $this->createProcessor();

        // Initialisation : donneesJour réinitialisées
        $this->setInitialDonnees($processor);

        // Méthode à tester
        $method = new ReflectionMethod(VictronCsvProcessor::class, 'handleColumn');
        $method->setAccessible(true);

        // Infos colonne « alarm »
        $colonneInfoAlarm = [
            'source' => 'Battery Monitor [512]',
            'mesure' => 'Low voltage alarm',
            'cible'  => 'batterie',
            'type'   => 'alarm',
        ];

        // Première lecture : valeur “No alarm” → pas d’incrément
        $t = new DateTime('2023-01-02 10:00', new DateTimeZone('Europe/Paris'));
        $method->invoke($processor, $colonneInfoAlarm, 'No alarm', $t);

        // nb_alarmes doit rester à 0
        $donneesProp = new ReflectionProperty(VictronCsvProcessor::class, 'donneesJour');
        $donneesProp->setAccessible(true);
        $donnees = $donneesProp->getValue($processor);
        $this->assertSame(0, $donnees['batterie']['nb_alarmes']);

        // Deuxième lecture : valeur “Low voltage alarm” → incrément
        $method->invoke($processor, $colonneInfoAlarm, 'Low voltage alarm', $t);

        // nb_alarmes doit être 1
        $donnees = $donneesProp->getValue($processor);
        $this->assertSame(1, $donnees['batterie']['nb_alarmes']);
    }

    // Accès aux propriétés privées d’un objet (utilisé surtout pour les entités).
    private function getEntityProperty(object $entity, string $propertyName)
    {
        $prop = new ReflectionProperty($entity, $propertyName);
        $prop->setAccessible(true);
        return $prop->getValue($entity);
    }


    public function testSauvegarderJourUpdatesExistingJour(): void
    {
        // Stub couleur → codeJour = 1 (BLEU)
        $date = new \DateTimeImmutable('2023-01-02');
        $url  = 'https://www.api-couleur-tempo.fr/api/jourTempo/' . $date->format('Y-m-d');
        $this->setStubResponse($url, '{"codeJour":1}');

        // Mocks
        $entityManagerMock = $this->createMock(EntityManagerInterface::class);
        $queryMock         = $this->createMock(\Doctrine\ORM\Query::class);

        $existingJour = new Jour();

        $entityManagerMock
            ->expects($this->once())
            ->method('createQuery')
            ->with('SELECT j FROM App\Entity\Jour j WHERE j.dateJour = :d')
            ->willReturn($queryMock);

        $queryMock
            ->expects($this->once())
            ->method('setParameter')
            ->with(
                'd',
                $date,
                Types::DATE_MUTABLE
            )
            ->willReturnSelf();

        $queryMock
            ->expects($this->once())
            ->method('getOneOrNullResult')
            ->willReturn($existingJour);

        // Persist on the same instance
        $entityManagerMock
            ->expects($this->once())
            ->method('persist')
            ->with($this->identicalTo($existingJour));

        $entityManagerMock
            ->expects($this->once())
            ->method('flush');

        /* ---------- Création du service ------------------- */
        $importRepo   = $this->createMock(ImportRepository::class);
        $kernel       = $this->createMock(KernelInterface::class);
        $kernel->method('getProjectDir')->willReturn('/tmp/project');
        $grilleRepo   = $this->createMock(GrilleTarifaireRepository::class);
        $jourRepo     = $this->createMock(JourRepository::class);

        $processor = new VictronCsvProcessor(
            $importRepo,
            $kernel,
            $grilleRepo,
            $jourRepo,
            $entityManagerMock
        );

        /* ---------- Préparer l’état interne ------------------- */
        // previousDate
        $prevDateProp = new ReflectionProperty(VictronCsvProcessor::class, 'previousDate');
        $prevDateProp->setAccessible(true);
        $prevDateProp->setValue($processor, '2023-01-02');

        // donneesJour (exemple complet)
        $donnees = [
            'batterie' => [
                'soc_min'   => 40,
                'soc_max'   => 60,
                'soh'       => 95,
                'temp_min'  => 15,
                'temp_max'  => 35,
                'nb_alarmes' => 2,
            ],
            'consommation' => [
                'energie_consommee_hc' => 5.5,
                'energie_consommee_hp' => 6.7,
            ],
            'import' => [
                'energie_importe_hc' => 15,
                'energie_importe_hp' => 20,
            ],
            'production' => [
                'energie_prod_hp'          => 12.3,
                'energie_prod_hc'          => 10.5,
                'puissance_max'            => 5000,
                'heure_puissance_max'      => '12:30:00',
            ],
            've' => [
                'energie_hc' => 8.9,
                'energie_hp' => 20,
            ],
        ];
        $donneesProp = new ReflectionProperty(VictronCsvProcessor::class, 'donneesJour');
        $donneesProp->setAccessible(true);
        $donneesProp->setValue($processor, $donnees);

        /* ---------- Exécution de la méthode ------------------- */
        $method = new ReflectionMethod(VictronCsvProcessor::class, 'sauvegarderJour');
        $method->setAccessible(true);
        $method->invoke($processor);

        /* ---------- Vérifications sur l’entité existante --------- */
        // Couleur
        $this->assertSame(CouleurJour::BLEU, $this->getEntityProperty($existingJour, 'couleur'));

        // Production
        $this->assertSame('10.5', $this->getEntityProperty($existingJour, 'productionEnergieHC'));
        $this->assertSame('5000', $this->getEntityProperty($existingJour, 'productionPuissanceMax'));
        $heure = $this->getEntityProperty($existingJour, 'productionHeurePuissanceMax');
        $this->assertInstanceOf(\DateTime::class, $heure);
        $this->assertSame('12:30:00', $heure->format('H:i:s'));

        // Import
        $this->assertSame('15', $this->getEntityProperty($existingJour, 'energieImporteeHC'));

        // Batterie
        $this->assertSame('40', $this->getEntityProperty($existingJour, 'socMin'));
    }

    public function testSauvegarderJourCreatesNewEntityWhenNoneFound(): void
    {
        // Stub couleur → codeJour = 1 (BLEU)
        $date = new \DateTimeImmutable('2023-01-02');
        $url  = 'https://www.api-couleur-tempo.fr/api/jourTempo/' . $date->format('Y-m-d');
        $this->setStubResponse($url, '{"codeJour":1}');

        /* ---------- Mocks ------------------------------------ */
        $entityManagerMock = $this->createMock(EntityManagerInterface::class);
        $queryMock         = $this->createMock(\Doctrine\ORM\Query::class);

        $entityManagerMock
            ->expects($this->once())
            ->method('createQuery')
            ->with('SELECT j FROM App\Entity\Jour j WHERE j.dateJour = :d')
            ->willReturn($queryMock);

        $queryMock
            ->expects($this->once())
            ->method('setParameter')
            ->with(
                'd',
                $date,
                Types::DATE_MUTABLE
            )
            ->willReturnSelf();

        $queryMock
            ->expects($this->once())
            ->method('getOneOrNullResult')
            ->willReturn(null);   // pas d’entité existante

        // Capture l’objet persiste
        $persisted = null;
        $entityManagerMock
            ->expects($this->once())
            ->method('persist')
            ->willReturnCallback(function ($jour) use (&$persisted) {
                $persisted = $jour;
            });

        $entityManagerMock
            ->expects($this->once())
            ->method('flush');

        /* ---------- Service --------------------------------- */
        $importRepo   = $this->createMock(ImportRepository::class);
        $kernel       = $this->createMock(KernelInterface::class);
        $kernel->method('getProjectDir')->willReturn('/tmp/project');
        $grilleRepo   = $this->createMock(GrilleTarifaireRepository::class);
        $jourRepo     = $this->createMock(JourRepository::class);

        $processor = new VictronCsvProcessor(
            $importRepo,
            $kernel,
            $grilleRepo,
            $jourRepo,
            $entityManagerMock
        );

        /* ---------- Préparer l’état interne ------------------- */
        // previousDate
        $prevDateProp = new ReflectionProperty(VictronCsvProcessor::class, 'previousDate');
        $prevDateProp->setAccessible(true);
        $prevDateProp->setValue($processor, '2023-01-02');

        // donneesJour (exemple complet)
        $donnees = [
            'batterie' => [
                'soc_min'   => 40,
                'soc_max'   => 60,
                'soh'       => 95,
                'temp_min'  => 15,
                'temp_max'  => 35,
                'nb_alarmes' => 2,
            ],
            'consommation' => [
                'energie_consommee_hc' => 5.5,
                'energie_consommee_hp' => 6.7,
            ],
            'import' => [
                'energie_importe_hc' => 15,
                'energie_importe_hp' => 20,
            ],
            'production' => [
                'energie_prod_hp'          => 12.3,
                'energie_prod_hc'          => 10.5,
                'puissance_max'            => 5000,
                'heure_puissance_max'      => '12:30:00',
            ],
            've' => [
                'energie_hc' => 8.9,
                'energie_hp' => 20,
            ],
        ];
        $donneesProp = new ReflectionProperty(VictronCsvProcessor::class, 'donneesJour');
        $donneesProp->setAccessible(true);
        $donneesProp->setValue($processor, $donnees);

        /* ---------- Exécution de la méthode ------------------- */
        $method = new ReflectionMethod(VictronCsvProcessor::class, 'sauvegarderJour');
        $method->setAccessible(true);
        $method->invoke($processor);

        /* ---------- Vérifications sur l’entité créée --------- */
        $this->assertInstanceOf(Jour::class, $persisted);

        // dateJour
        $dateJour = $this->getEntityProperty($persisted, 'dateJour');
        $this->assertInstanceOf(\DateTimeInterface::class, $dateJour);
        $this->assertSame('2023-01-02', $dateJour->format('Y-m-d'));

        // Couleur
        $this->assertSame(CouleurJour::BLEU, $this->getEntityProperty($persisted, 'couleur'));

        // Production
        $this->assertSame('10.5', $this->getEntityProperty($persisted, 'productionEnergieHC'));
        $this->assertSame('5000', $this->getEntityProperty($persisted, 'productionPuissanceMax'));
        $heure = $this->getEntityProperty($persisted, 'productionHeurePuissanceMax');
        $this->assertInstanceOf(\DateTime::class, $heure);
        $this->assertSame('12:30:00', $heure->format('H:i:s'));

        // Import
        $this->assertSame('15', $this->getEntityProperty($persisted, 'energieImporteeHC'));

        // Batterie
        $this->assertSame('40', $this->getEntityProperty($persisted, 'socMin'));
    }

    public function testSauvegarderJourThrowsExceptionOnInvalidDate(): void
    {
        /* ---------- Service --------------------------------- */
        $importRepo   = $this->createMock(ImportRepository::class);
        $kernel       = $this->createMock(KernelInterface::class);
        $kernel->method('getProjectDir')->willReturn('/tmp/project');
        $grilleRepo   = $this->createMock(GrilleTarifaireRepository::class);
        $jourRepo     = $this->createMock(JourRepository::class);
        $entityManagerMock = $this->createMock(EntityManagerInterface::class);

        $processor = new VictronCsvProcessor(
            $importRepo,
            $kernel,
            $grilleRepo,
            $jourRepo,
            $entityManagerMock
        );

        /* ---------- Préparer l’état interne ------------------- */
        $prevDateProp = new ReflectionProperty(VictronCsvProcessor::class, 'previousDate');
        $prevDateProp->setAccessible(true);
        $prevDateProp->setValue($processor, 'invalid-date');

        /* ---------- Attendre l’exception --------------------- */
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Date invalide');

        /* ---------- Exécution de la méthode ------------------- */
        $method = new ReflectionMethod(VictronCsvProcessor::class, 'sauvegarderJour');
        $method->setAccessible(true);
        $method->invoke($processor);
    }

    /**
     * Le fichier CSV n'existe pas → exception « Impossible d'ouvrir le fichier CSV, le chemin n'existe pas. »
     */
    public function testTraiterCSVCannotOpenFileThrowsException(): void
    {
        $processor = $this->createProcessor();
        $importId  = 99999; // aucun fichier

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Impossible d\'ouvrir le fichier CSV, le chemin n\'existe pas.');

        $processor->traiterCSV($importId);
    }

    /**
     * Le fichier existe mais n'est pas lisible → exception « Impossible d'ouvrir le fichier CSV, le chemin n'existe pas. »
     */
    public function testTraiterCSVCannotOpenFileThrowsException2(): void
    {
        $importId = 22222;
        $path     = '/tmp/project/var/imports/' . $importId . '.csv';

        // Crée un fichier vide mais sans permission de lecture
        mkdir(dirname($path), 0777, true);
        file_put_contents($path, '');
        chmod($path, 0000);

        $processor = $this->createProcessor();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Impossible d\'ouvrir le fichier CSV, le chemin n\'existe pas.');

        try {
            $processor->traiterCSV($importId);
        } finally {
            // Restaure les permissions pour pouvoir supprimer
            chmod($path, 0644);
            unlink($path);
            @rmdir(dirname($path));
        }
    }

    /**
     * Cas normal : deux jours complets – on vérifie que les dates de début/fin retournées sont correctes.
     */
    public function testTraiterCSVReturnsCorrectDates(): void
    {
        $importId = 44444;

        /* ------------------------------------------------------------------ */
        /* Mock complet d’EntityManager pour sauvegarderJour() ---------------- */
        $importRepo   = $this->createMock(ImportRepository::class);
        $kernel       = $this->createMock(KernelInterface::class);
        $kernel->method('getProjectDir')->willReturn('/tmp/project');
        $grilleRepo   = $this->createMock(GrilleTarifaireRepository::class);
        $jourRepo     = $this->createMock(JourRepository::class);

        // Mock EntityManager + Query
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $query         = $this->createMock(\Doctrine\ORM\Query::class);
        $entityManager
            ->expects($this->any())
            ->method('createQuery')
            ->willReturn($query);
        $query
            ->expects($this->any())
            ->method('setParameter')
            ->willReturnSelf();
        $query
            ->expects($this->any())
            ->method('getOneOrNullResult')
            ->willReturn(null);          // aucune entité existante

        $entityManager
            ->expects($this->any())
            ->method('persist');
        $entityManager
            ->expects($this->any())
            ->method('flush');

        $processor = new VictronCsvProcessor(
            $importRepo,
            $kernel,
            $grilleRepo,
            $jourRepo,
            $entityManager
        );

        /* ------------------------------------------------------------------ */
        /* Prépare le fichier CSV complet (20 colonnes) --------------------- */
        // Récupère les colonnes voulues
        $property      = new ReflectionProperty(VictronCsvProcessor::class, 'colonnesVoulues');
        $property->setAccessible(true);
        $columnsWanted = $property->getValue($processor);

        /* ---- Header (sources) ------------------------------------------- */
        $headerSources  = ['']; // placeholder pour le timestamp
        foreach ($columnsWanted as $col) {
            $headerSources[] = $col['source'];
        }
        $csvContent  = implode(',', $headerSources) . PHP_EOL;

        /* ---- Header (mesures) ------------------------------------------ */
        $headerMesures  = ['']; // placeholder
        foreach ($columnsWanted as $col) {
            $headerMesures[] = $col['mesure'];
        }
        $csvContent .= implode(',', $headerMesures) . PHP_EOL;

        /* ---- Ligne d'unités (inutile mais obligatoire) ----------------- */
        $csvContent .= str_repeat('unit,', count($columnsWanted)) . PHP_EOL;

        /* ---- Lignes de données (deux jours complets) ------------------- */
        // Dates à tester
        $rows = [
            '2023-01-02 07:00:00',
            '2023-01-03 08:00:00'
        ];

        foreach ($rows as $ts) {
            $values = [];
            foreach ($columnsWanted as $col) {
                if (in_array($col['type'], ['kWh', 'W', '%', 'C'])) {
                    $values[] = "0";
                } else { // alarm
                    $values[] = "No alarm";
                }
            }
            $csvContent .= $ts . ',' . implode(',', $values) . PHP_EOL;
        }

        /* ---- Stub API Tempo pour les deux dates ------------------------ */
        foreach ($rows as $row) {
            $dateStr = substr($row, 0, 10); // Y-m-d
            $url     = 'https://www.api-couleur-tempo.fr/api/jourTempo/' . $dateStr;
            $this->setStubResponse($url, '{"codeJour":1}');
        }

        /* ------------------------------------------------------------------ */
        /* Enregistre le fichier temporaire --------------------------------- */
        $path = '/tmp/project/var/imports/' . $importId . '.csv';
        mkdir(dirname($path), 0777, true);
        file_put_contents($path, $csvContent);

        /* ------------------------------------------------------------------ */
        /* Appelle la méthode à tester ------------------------------------- */
        $result = $processor->traiterCSV($importId);

        /* ------------------------------------------------------------------ */
        /* Vérifie les dates de début et fin ------------------------------- */
        $expectedStart = new \DateTime('2023-01-02 07:00:00', new \DateTimeZone('Europe/Paris'));
        $expectedEnd   = new \DateTime('2023-01-03 08:00:00', new \DateTimeZone('Europe/Paris'));

        $this->assertEquals($expectedStart, $result['dateDebut']);
        $this->assertEquals($expectedEnd, $result['dateFin']);

        /* ------------------------------------------------------------------ */
        /* Nettoyage -------------------------------------------------------- */
        unlink($path);
        @rmdir(dirname($path));
    }

    /**
     * Fichier sans ligne de données – on s’attend à des dates nulles.
     */
    public function testTraiterCSVNoDataRowsReturnsNullDates(): void
    {
        $importId = 55555;

        /* ------------------------------------------------------------------ */
        /* Mock complet d’EntityManager pour sauvegarderJour() ---------------- */
        $importRepo   = $this->createMock(ImportRepository::class);
        $kernel       = $this->createMock(KernelInterface::class);
        $kernel->method('getProjectDir')->willReturn('/tmp/project');
        $grilleRepo   = $this->createMock(GrilleTarifaireRepository::class);
        $jourRepo     = $this->createMock(JourRepository::class);

        // Mock EntityManager + Query
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $query         = $this->createMock(\Doctrine\ORM\Query::class);
        $entityManager
            ->expects($this->any())
            ->method('createQuery')
            ->willReturn($query);
        $query
            ->expects($this->any())
            ->method('setParameter')
            ->willReturnSelf();
        $query
            ->expects($this->any())
            ->method('getOneOrNullResult')
            ->willReturn(null);          // aucune entité existante

        $entityManager
            ->expects($this->any())
            ->method('persist');
        $entityManager
            ->expects($this->any())
            ->method('flush');

        $processor = new VictronCsvProcessor(
            $importRepo,
            $kernel,
            $grilleRepo,
            $jourRepo,
            $entityManager
        );

        /* ------------------------------------------------------------------ */
        /* Prépare le fichier CSV complet mais sans lignes de données --------- */
        // Récupère les colonnes voulues
        $property      = new ReflectionProperty(VictronCsvProcessor::class, 'colonnesVoulues');
        $property->setAccessible(true);
        $columnsWanted = $property->getValue($processor);

        /* ---- Header (sources) ------------------------------------------- */
        $headerSources  = ['']; // placeholder
        foreach ($columnsWanted as $col) {
            $headerSources[] = $col['source'];
        }
        $csvContent  = implode(',', $headerSources) . PHP_EOL;

        /* ---- Header (mesures) ------------------------------------------ */
        $headerMesures  = ['']; // placeholder
        foreach ($columnsWanted as $col) {
            $headerMesures[] = $col['mesure'];
        }
        $csvContent .= implode(',', $headerMesures) . PHP_EOL;

        /* ---- Ligne d'unités (inutile mais obligatoire) ----------------- */
        $csvContent .= str_repeat('unit,', count($columnsWanted)) . PHP_EOL;

        // Pas de lignes de données

        /* ------------------------------------------------------------------ */
        /* Enregistre le fichier temporaire --------------------------------- */
        $path = '/tmp/project/var/imports/' . $importId . '.csv';
        mkdir(dirname($path), 0777, true);
        file_put_contents($path, $csvContent);

        /* ------------------------------------------------------------------ */
        /* Appelle la méthode à tester ------------------------------------- */
        $result = $processor->traiterCSV($importId);

        /* ------------------------------------------------------------------ */
        /* Vérifie que les dates sont nulles --------------------------------*/
        $this->assertNull($result['dateDebut']);
        $this->assertNull($result['dateFin']);

        /* ------------------------------------------------------------------ */
        /* Nettoyage -------------------------------------------------------- */
        unlink($path);
        @rmdir(dirname($path));
    }

    public function testGetPlagesHorairesCachesRepositoryCallsOnlyOnce(): void
    {
        // ------------------------------------------------------------------
        // Préparer les mocks (sauf GrilleTarifaireRepository qui est fourni ci‑dessous)
        $importRepo   = $this->createMock(ImportRepository::class);
        $kernel       = $this->createMock(KernelInterface::class);
        $kernel->method('getProjectDir')->willReturn('/tmp/project');
        $jourRepo     = $this->createMock(JourRepository::class);
        $entityManager = $this->createMock(EntityManagerInterface::class);

        // ------------------------------------------------------------------
        // Mock du repository des plages horaires
        $plageData = [
            ['deb' => new \DateTimeImmutable('2023-01-02 06:00'), 'fin' => new \DateTimeImmutable('2023-01-02 18:00'), 'type' => TypeHoraire::HC],
        ];
        $grilleRepo = $this->createMock(GrilleTarifaireRepository::class);
        $grilleRepo
            ->expects($this->once())                         // **une seule** appel attendu
            ->method('trouverPlagesHoraires')
            ->with(new \DateTimeImmutable('2023-01-02'))
            ->willReturn($plageData);

        // ------------------------------------------------------------------
        // Instanciation du service avec ce mock
        $processor = new VictronCsvProcessor(
            $importRepo,
            $kernel,
            $grilleRepo,
            $jourRepo,
            $entityManager
        );

        // ------------------------------------------------------------------
        // Accès à la méthode privée
        $method = new ReflectionMethod(VictronCsvProcessor::class, 'getPlagesHoraires');
        $method->setAccessible(true);

        // Première appel : récupère depuis le repo
        $first  = $method->invoke($processor, '2023-01-02');

        // Deuxième appel : doit renvoyer le même tableau sans appeler à nouveau le repo
        $second = $method->invoke($processor, '2023-01-02');

        $this->assertSame($plageData, $first);
        $this->assertSame($plageData, $second);
    }
    public function testHandleBatteryTemperatureNumericUpdatesMinMax(): void
    {
        $processor = $this->createProcessor();
        $this->setInitialDonnees($processor);

        $info      = ['mesure' => 'Battery temperature'];
        $handleMethod = new ReflectionMethod(VictronCsvProcessor::class, 'handleBattery');
        $handleMethod->setAccessible(true);
        $donneesProp = new ReflectionProperty(VictronCsvProcessor::class, 'donneesJour');
        $donneesProp->setAccessible(true);

        // 1️⃣ Première valeur
        $handleMethod->invoke($processor, $info, 25.0);
        $donnees = $donneesProp->getValue($processor);
        $this->assertSame(25.0, $donnees['batterie']['temp_min']);
        $this->assertSame(25.0, $donnees['batterie']['temp_max']);

        // 2️⃣ Valeur plus basse
        $handleMethod->invoke($processor, $info, 20.0);
        $donnees = $donneesProp->getValue($processor);
        $this->assertSame(20.0, $donnees['batterie']['temp_min']);
        $this->assertSame(25.0, $donnees['batterie']['temp_max']);

        // 3️⃣ Valeur plus haute
        $handleMethod->invoke($processor, $info, 30.0);
        $donnees = $donneesProp->getValue($processor);
        $this->assertSame(20.0, $donnees['batterie']['temp_min']);
        $this->assertSame(30.0, $donnees['batterie']['temp_max']);
    }
    
    public function testSauvegarderJourMapsAllFieldsIncludingZeroValues(): void
    {
        // ------------------------------------------------------------------
        // Stub de la couleur Tempo
        $date = new \DateTimeImmutable('2023-01-02');
        $url  = 'https://www.api-couleur-tempo.fr/api/jourTempo/' . $date->format('Y-m-d');
        $this->setStubResponse($url, '{"codeJour":1}'); // BLEU

        // ------------------------------------------------------------------
        // Mocks EntityManager / Query
        $entityManagerMock = $this->createMock(EntityManagerInterface::class);
        $queryMock         = $this->createMock(\Doctrine\ORM\Query::class);

        $entityManagerMock
            ->expects($this->once())
            ->method('createQuery')
            ->with('SELECT j FROM App\Entity\Jour j WHERE j.dateJour = :d')
            ->willReturn($queryMock);
        $queryMock
            ->expects($this->once())
            ->method('setParameter')
            ->with(
                'd',
                $date,
                Types::DATE_MUTABLE
            )
            ->willReturnSelf();
        $queryMock
            ->expects($this->once())
            ->method('getOneOrNullResult')
            ->willReturn(null);   // pas d’entité existante

        // Capture de l’objet persiste
        $persisted = null;
        $entityManagerMock
            ->expects($this->once())
            ->method('persist')
            ->willReturnCallback(function ($jour) use (&$persisted) {
                $persisted = $jour;
            });
        $entityManagerMock
            ->expects($this->once())
            ->method('flush');

        // ------------------------------------------------------------------
        // Service
        $importRepo   = $this->createMock(ImportRepository::class);
        $kernel       = $this->createMock(KernelInterface::class);
        $kernel->method('getProjectDir')->willReturn('/tmp/project');
        $grilleRepo   = $this->createMock(GrilleTarifaireRepository::class);
        $jourRepo     = $this->createMock(JourRepository::class);

        $processor = new VictronCsvProcessor(
            $importRepo,
            $kernel,
            $grilleRepo,
            $jourRepo,
            $entityManagerMock
        );

        // ------------------------------------------------------------------
        // Préparer l’état interne
        $prevDateProp = new ReflectionProperty(VictronCsvProcessor::class, 'previousDate');
        $prevDateProp->setAccessible(true);
        $prevDateProp->setValue($processor, '2023-01-02');

        $donnees = [
            'batterie' => [
                'soc_min'   => 0,
                'soc_max'   => 0,
                'soh'       => 0,
                'temp_min'  => 0,
                'temp_max'  => 0,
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
                'energie_prod_hp'   => 0,
                'energie_prod_hc'   => 0,
                'puissance_max'     => 0,
                'heure_puissance_max' => null,
            ],
            've' => [
                'energie_hc' => 0,
                'energie_hp' => 0,
            ],
        ];
        $donneesProp = new ReflectionProperty(VictronCsvProcessor::class, 'donneesJour');
        $donneesProp->setAccessible(true);
        $donneesProp->setValue($processor, $donnees);

        // ------------------------------------------------------------------
        // Exécution
        $method = new ReflectionMethod(VictronCsvProcessor::class, 'sauvegarderJour');
        $method->setAccessible(true);
        $method->invoke($processor);

        // ------------------------------------------------------------------
        // Assertions sur l’entité persistée
        $this->assertInstanceOf(Jour::class, $persisted);

        // Couleur
        $this->assertSame(CouleurJour::BLEU, $this->getEntityProperty($persisted, 'couleur'));

        // Production (tout converti en string "0")
        $this->assertSame('0', $this->getEntityProperty($persisted, 'productionEnergieHC'));
        $this->assertSame('0', $this->getEntityProperty($persisted, 'productionEnergieHP'));
        $this->assertSame('0', $this->getEntityProperty($persisted, 'productionPuissanceMax'));
        $this->assertNull($this->getEntityProperty($persisted, 'productionHeurePuissanceMax'));

        // Import
        $this->assertSame('0', $this->getEntityProperty($persisted, 'energieImporteeHC'));
        $this->assertSame('0', $this->getEntityProperty($persisted, 'energieImporteeHP'));

        // Consommation
        $this->assertSame('0', $this->getEntityProperty($persisted, 'energieConsommeeHC'));
        $this->assertSame('0', $this->getEntityProperty($persisted, 'energieConsommeeHP'));

        // Batterie
        $this->assertSame('0', $this->getEntityProperty($persisted, 'socMin'));
        $this->assertSame('0', $this->getEntityProperty($persisted, 'socMax'));
        $this->assertSame('0', $this->getEntityProperty($persisted, 'soh'));
        $this->assertSame('0', $this->getEntityProperty($persisted, 'temperatureMin'));
        $this->assertSame('0', $this->getEntityProperty($persisted, 'temperatureMax'));

        // Nb alarmes
        $this->assertSame(0, $this->getEntityProperty($persisted, 'nbAlarmes'));

        // VE
        $this->assertSame('0', $this->getEntityProperty($persisted, 'veEnergieHC'));
        $this->assertSame('0', $this->getEntityProperty($persisted, 'veEnergieHP'));
    }
}
