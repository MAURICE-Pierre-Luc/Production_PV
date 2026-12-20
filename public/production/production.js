const API_LINK_JOUR = "/api/jour";

const API_LINK_TARIFS = "/api/grille-tarifaire";

let dataPeriod = [];
let tarifPeriod = [];
let puissances = [];

async function getDataPeriod(dateDebut, dateFin) {

    const response = await fetch(`${API_LINK_JOUR}/period?dateDebut=${dateDebut}&dateFin=${dateFin}`)
    const resultat = await response.json();

    if (!response.ok) {
        throw new Error(
            resultat.message
            || resultat.error
            || `Erreur HTTP ${response.status}`
        );
    }
    if (resultat.length === 0) {
        console.log("La liste des jours est vide");
    }
    console.log(resultat);
    return resultat;
}

async function getTarifsPeriod(dateDebut, dateFin) {
    const response = await fetch(`${API_LINK_TARIFS}/period?dateDebut=${dateDebut}&dateFin=${dateFin}`)
    const resultat = await response.json();

    if (!response.ok) {
        throw new Error(
            resultat.message
            || resultat.error
            || `Erreur HTTP ${response.status}`
        );
    }
    if (resultat.length === 0) {
        console.log("La liste de tarifs est vide");
    }
    console.log(resultat);
    return resultat;
}

async function getPuissances() {
    const response = await fetch(`${API_LINK_TARIFS}/puissances`)
    const resultat = await response.json();

    if (!response.ok) {
        throw new Error(
            resultat.message
            || resultat.error
            || `Erreur HTTP ${response.status}`
        );
    }
    if (resultat.length === 0) {
        console.log("La liste de tarifs est vide");
    }
    console.log(resultat);
    return resultat;

}

function emptyGraphs() {
    const charts = [
        chartGlobalView,
        chartDailyIndividualPrice,
        chartGlobalIndividualPrice,
        chartCumulativeCost,
        chartDailyConso,
        chartDailyAutoConso,
        chartOriginConso,
        chartBatterySOC,
        chartBatterySOH
    ];

    charts.forEach(chart => {
        chart.data.labels = [];

        chart.data.datasets.forEach(dataset => {
            dataset.data = [];
        });

        chart.update();
    });
}

document.getElementById('apply-period').addEventListener("click", async () => {
    try {
        let dateDebut = document.getElementById('start-date').value;
        let dateFin = document.getElementById('end-date').value;

        if (!dateDebut || !dateFin || dateDebut > dateFin) {
            console.error("Période invalide");
            return;
        }

        const [nouvellesDonnees, nouveauxTarifs] = await Promise.all([getDataPeriod(dateDebut, dateFin), getTarifsPeriod(dateDebut, dateFin)]);

        dataPeriod = nouvellesDonnees;
        tarifPeriod = nouveauxTarifs;

        dateDebut = new Date(dateDebut).toLocaleDateString('fr-FR');
        dateFin = new Date(dateFin).toLocaleDateString('fr-FR');

        document.getElementById('chart-period').textContent = `${dateDebut} → ${dateFin}`;
        document.getElementById('selected-period').textContent = `${dateDebut} → ${dateFin}`;

        emptyGraphs();

        globalView(dataPeriod);
        rentabilityView(dataPeriod, tarifPeriod, Number(listePuissanceRenta.value));
        autonomyView(dataPeriod);

    } catch (error) {
        console.error(error);
    }
})

document.addEventListener("DOMContentLoaded", async () => {
    try {
        puissances = await getPuissances();
        ajouterPuissances(puissances);
    } catch (error) {
        console.error(error);
    }
});

document.querySelectorAll('.tab').forEach((btn) => btn.addEventListener('click', () => {
    document.querySelectorAll('.tab').forEach((b) => b.classList.toggle('active', b === btn));
    document.querySelectorAll('.tab-panel').forEach((p) => p.classList.toggle('active', p.id === 'panel-' + btn.dataset.tab));
}));

/**
 * Calcule les indicateurs globaux d’une série de données journalières.
 *
 * @param {Array<Object>} dataPeriod  – Tableau d’objets JSON (ex. la réponse API)
 */
function globalView(dataPeriod) {
    /* ---------- Accumulateurs ---------- */
    let totalProd = 0;          // kWh
    let totalCons = 0;          // kWh
    let totalImport = 0;          // kWh
    let totalDirectSelfCons = 0;  // kWh (PV → maison directement)

    let maxProd = 0;
    let bestProdDayStr = '';      // string « dd/mm/yyyy »

    /* ---------- Parcours quotidien ---------- */
    dataPeriod.forEach(entry => {
        const prodHC = Number(entry.production.energieHC) ?? 0;
        const prodHP = Number(entry.production.energieHP) ?? 0;
        const consHC = Number(entry.consommation.energieConsommeeHC) ?? 0;
        const consHP = Number(entry.consommation.energieConsommeeHP) ?? 0;
        const impHC = Number(entry.reseau.energieImporteeHC) ?? 0;
        const impHP = Number(entry.reseau.energieImporteeHP) ?? 0;

        /* ----- valeurs quotidiennes ----- */
        const dailyProd = prodHC + prodHP;          // kWh PV
        const dailyCons = consHC + consHP;          // kWh maison
        const dailyImp = impHC + impHP;            // kWh importé

        /* ----- auto‑consommation directe (PV → maison) ----- */
        const dailyDirectSelfCons = Math.min(dailyProd, dailyCons);

        /* ----- accumulation ----- */
        totalProd += dailyProd;
        totalCons += dailyCons;
        totalImport += dailyImp;
        totalDirectSelfCons += dailyDirectSelfCons;

        chartGlobalView.data.labels.push(entry.dateJour);
        chartGlobalView.data.datasets[0].data.push(dailyProd);
        chartGlobalView.data.datasets[1].data.push(dailyCons);
        chartGlobalView.data.datasets[2].data.push(dailyImp);
        chartGlobalView.data.datasets[3].data.push(dailyDirectSelfCons);

        /* ----- jour de pic production ----- */
        if (dailyProd > maxProd) {
            maxProd = dailyProd;
            bestProdDayStr = new Date(entry.dateJour).toLocaleDateString('fr-FR');
        }
    });

    chartGlobalView.update();

    /* ---------- Calculs finaux ---------- */
    const nDays = dataPeriod.length;
    const round2 = x => Math.trunc(x * 100) / 100;      // arrondi à 2 décimales

    const avgProd = round2(totalProd / nDays);
    const pctDirectSelfCons = totalProd > 0
        ? round2((totalDirectSelfCons / totalProd) * 100)
        : 0;

    /* ---------- Mise à jour du DOM ---------- */
    document.getElementById('production').textContent = round2(totalProd);
    document.getElementById('consumption').textContent = round2(totalCons);
    document.getElementById('imported').textContent = round2(totalImport);

    document.getElementById('self-kwh-direct').textContent = round2(totalDirectSelfCons);
    document.getElementById('self-consumption').textContent = pctDirectSelfCons;

    document.getElementById('average-production').textContent = avgProd;
    document.getElementById('max-production').textContent = round2(maxProd);
    document.getElementById('best-day').textContent = bestProdDayStr;
}


const chartGlobalView = new Chart(document.getElementById('chart-overview'), {
    type: 'line',
    data: {
        labels: [],
        datasets: [
            { label: 'Production', data: [], borderColor: '#e0a100', backgroundColor: '#e0a100', borderWidth: 2, pointRadius: 0, tension: 0 },
            { label: 'Consommation', data: [], borderColor: '#2b6cb0', backgroundColor: '#2b6cb0', borderWidth: 2, pointRadius: 0, tension: 0 },
            { label: 'Importée', data: [], borderColor: '#b3402f', backgroundColor: '#b3402f', borderWidth: 2, pointRadius: 0, tension: 0 },
            { label: 'Énergie autoconsommée', data: [], borderColor: '#2a7d46', backgroundColor: '#2a7d46', borderWidth: 2, pointRadius: 0 }
        ]
    },
    options: {
        responsive: true,
        maintainAspectRatio: false,
        interaction: { mode: 'index', intersect: false },
        plugins: {
            legend: { position: 'bottom' },
            tooltip: { callbacks: { label: (c) => `${c.dataset.label} : ${c.parsed.y.toFixed(2)} kWh` } }
        },
        scales: {
            y: { beginAtZero: true, title: { display: true, text: 'kWh' } },
            x: { ticks: { maxTicksLimit: 6 } }
        }
    }
});

const listePuissanceRenta = document.getElementById('liste-puiss-renta');

/**
 * Affiche les rentabilités journalières / cumulées.
 *
 * @param {Array<Object>} dataPeriod   – Tableau d’objets JSON (ex. la réponse API)
 * @param {Array<Object>} tarifPeriod  – Liste des tarifs (pour `trouverTarif`)
 * @param {number} puissance          – Puissance de l'abonnement (en kVA)
 */
function rentabilityView(dataPeriod, tarifPeriod, puissance) {

    /* ──────────────────────  Données pour les graphiques  ────────────────────── */
    const labels = [];
    const dataAutoConsommation = [];   // Économies journalières (auto‑consommation)
    const dataReseau = [];   // Coût d’import journalier
    const dataVE = [];   // Coût d’usage du VE (si besoin)
    const dataCumulSans = [];   // Facture sans auto‑production (tout acheté)
    const dataCumulAvec = [];   // Facture avec auto‑production

    /* ──────────────────────  Accumulateurs  ────────────────────── */
    let totalAutoConsommation = 0;
    let totalReseau = 0;
    let totalVE = 0;

    let cumulSans = 0;
    let cumulAvec = 0;

    /* ──────────────────────  Parcours quotidien  ────────────────────── */
    dataPeriod.forEach(entry => {

        // ----- Valeurs quotidiennes (HC + HP) -----
        const prodHC = Number(entry.production.energieHC ?? 0);
        const prodHP = Number(entry.production.energieHP ?? 0);
        const consHC = Number(entry.consommation.energieConsommeeHC ?? 0);
        const consHP = Number(entry.consommation.energieConsommeeHP ?? 0);
        const impHC = Number(entry.reseau.energieImporteeHC ?? 0);
        const impHP = Number(entry.reseau.energieImporteeHP ?? 0);

        /* ──────────────────────  Tarifs ────────────────────── */
        const tarifHC = Number(trouverTarif(tarifPeriod, entry.dateJour, entry.couleur, puissance, "HC"));
        const tarifHP = Number(trouverTarif(tarifPeriod, entry.dateJour, entry.couleur, puissance, "HP"));

        /* ──────────────────────  Auto‑consommation directe (PV → maison) ─────── */
        // Le PV ne peut consommer que ce qui est produit
        const autoConsHC = Math.min(prodHC, consHC);
        const autoConsHP = Math.min(prodHP, consHP);

        /* ──────────────────────  Coûts journaliers ─────────────────────── */
        const dailyCostProd = prodHC * tarifHC + prodHP * tarifHP;   // revenu / valeur PV
        const dailyCostConsumption = consHC * tarifHC + consHP * tarifHP;
        const dailyCostImport = impHC * tarifHC + impHP * tarifHP;

        // Économies grâce à l’auto‑consommation
        const dailyCostAutoConsommation = autoConsHC * tarifHC + autoConsHP * tarifHP;

        /* ----- Valeurs pour les graphiques (barres empilées) ----- */
        labels.push(entry.dateJour);
        dataAutoConsommation.push(Math.trunc(dailyCostAutoConsommation * 100) / 100);
        dataReseau.push(Math.trunc(dailyCostImport * 100) / 100);

        // Si vous avez besoin du VE
        const veHC = Number(entry.vehiculeElectrique.energieHC ?? 0);
        const veHP = Number(entry.vehiculeElectrique.energieHP ?? 0);
        const dailyCostVE = (veHC + veHP) * ((tarifHC + tarifHP) / 2);
        dataVE.push(Math.trunc(dailyCostVE * 100) / 100);

        /* ----- Totaux pour le doughnut (rentabilité globale) ----- */
        totalAutoConsommation += dailyCostAutoConsommation;
        totalReseau += dailyCostImport;
        totalVE += dailyCostVE;

        /* ----- Facture cumulée : sans auto‑production / avec auto‑production ---- */
        cumulSans += dailyCostConsumption;   // tout acheté
        cumulAvec += dailyCostImport;        // import uniquement (PV remplace la consommation)

        dataCumulSans.push(Math.trunc(cumulSans * 100) / 100);
        dataCumulAvec.push(Math.trunc(cumulAvec * 100) / 100);
    });

    /* ──────────────────────  Mise à jour des graphiques  ────────────────────── */
    // Graphique journalier (barres empilées)
    chartDailyIndividualPrice.data.labels = labels;
    chartDailyIndividualPrice.data.datasets[0].data = dataAutoConsommation; // auto‑consommation
    chartDailyIndividualPrice.data.datasets[1].data = dataReseau;           // import
    chartDailyIndividualPrice.data.datasets[2].data = dataVE;              // VE (si besoin)

    // Graphique de répartition globale (doughnut)
    chartGlobalIndividualPrice.data.datasets[0].data = [
        Math.trunc(totalAutoConsommation * 100) / 100,
        Math.trunc(totalReseau * 100) / 100,
        Math.trunc(totalVE * 100) / 100
    ];

    // Graphique de facture cumulée
    chartCumulativeCost.data.labels = labels;
    chartCumulativeCost.data.datasets[0].data = dataCumulSans;   // tout acheté
    chartCumulativeCost.data.datasets[1].data = dataCumulAvec;   // avec auto‑production

    /* ──────────────────────  Actualisation des graphiques  ────────────────────── */
    chartDailyIndividualPrice.update();
    chartGlobalIndividualPrice.update();
    chartCumulativeCost.update();
}

/* -------------------------------------------------------------------------- */
/* Fonction utilitaire : trouve le tarif correspondant à une date, couleur,
   puissance et type d’heure (HC / HP).                                           */
function trouverTarif(tarifPeriod, dateRecherchee, couleurJour, puissance, typeHeure) {
    const date = new Date(dateRecherchee);

    const element = tarifPeriod.find(el => {
        const debut = new Date(el.dateDebut);
        const fin = new Date(el.dateFin);
        return date >= debut && date <= fin &&
            el.couleur === couleurJour &&
            Number(el.puissance) === puissance &&
            el.type === typeHeure;
    });

    return element ? Number(element.tarif) : null;
}

function ajouterPuissances(puissances) {
    listePuissanceRenta.replaceChildren();

    puissances.forEach(element => {
        const option = document.createElement("option");

        option.value = element;
        option.textContent = `${element} kVA`;

        listePuissanceRenta.appendChild(option);
    });

}

listePuissanceRenta.addEventListener("change", (event) => {
    rentabilityView(dataPeriod, tarifPeriod, Number(event.target.value));
});

const chartDailyIndividualPrice = new Chart(document.getElementById('chart-profit-split'), {
    type: 'bar',
    data: {
        labels: [],
        datasets: [
            { label: 'Autoconsommation', data: [], backgroundColor: '#e0a100' },
            { label: 'Réseau', data: [], backgroundColor: '#b3402f' },
            { label: 'VE', data: [], backgroundColor: '#7c4dab' }
        ]
    },
    options: {
        responsive: true,
        maintainAspectRatio: false,
        plugins: {
            title: { display: true, text: 'Valeur de la consommation par jour' },
            legend: { position: 'bottom' },
            tooltip: { callbacks: { label: (c) => `${c.dataset.label} : ${c.parsed.y.toFixed(2)} €` } }
        },
        scales: {
            x: { stacked: true, ticks: { maxTicksLimit: 6 } },
            y: { stacked: true, beginAtZero: true, title: { display: true, text: '€' } }
        }
    }
});

const chartGlobalIndividualPrice = new Chart(document.getElementById('chart-mix-profit'), {
    type: 'doughnut',
    data: {
        labels: ['Autoconsommation', 'Réseau', 'VE'],
        datasets: [
            { data: [], backgroundColor: ['#e0a100', '#b3402f', '#7c4dab'] }
        ]
    },
    options: {
        responsive: true,
        maintainAspectRatio: false,
        cutout: '65%',
        plugins: {
            title: { display: true, text: 'Répartition de la valeur de la consommation' },
            legend: { position: 'right' },
            tooltip: { callbacks: { label: (c) => `${c.label} : ${c.parsed.toFixed(2)} €` } }
        }
    }
});

const chartCumulativeCost = new Chart(document.getElementById('chart-cumul'), {
    type: 'line',
    data: {
        labels: [],
        datasets: [
            { label: 'Sans autoproduction', data: [], borderColor: '#b3402f', backgroundColor: '#b3402f', borderWidth: 2, pointRadius: 0 },
            { label: 'Avec autoproduction', data: [], borderColor: '#2a7d46', backgroundColor: '#2a7d46', borderWidth: 2, pointRadius: 0 }
        ]
    },
    options: {
        responsive: true,
        maintainAspectRatio: false,
        interaction: { mode: 'index', intersect: false },
        plugins: {
            title: { display: true, text: 'Facture cumulée' },
            legend: { position: 'bottom' },
            tooltip: { callbacks: { label: (c) => `${c.dataset.label} : ${c.parsed.y.toFixed(2)} €` } }
        },
        scales: {
            x: { ticks: { maxTicksLimit: 6 } },
            y: { beginAtZero: true, title: { display: true, text: '€' } }
        }
    }
});

/**
 * Affiche les indicateurs d’autonomie (auto‑consommation, taux d’auto‑consommation, origine de la consommation) pour une période donnée.
 *
 * @param {Array<Object>} dataPeriod   – Tableau JSON contenant production, consommation, import, batterie, etc. (voir exemple ci‑dessus).
 */
function autonomyView(dataPeriod) {

    /* ──────────────────────  Données pour les graphiques  ────────────────────── */
    const labels = [];
    const dataAutoConsommation = [];   // kWh auto‑consommés (PV → maison)
    const dataReseau = [];   // kWh importés
    const dataVE = [];   // kWh consommés par le VE
    const dataTaux = [];   // % d’auto‑consommation
    const dataSOCMax = [];   // SOC max (kWh ou %) – selon votre API
    const dataSOCMin = [];   // SOC min
    const dataSOH = [];   // SOH

    /* ──────────────────────  Accumulateurs pour le doughnut  ────────────────────── */
    let totalAutoConsommation = 0;
    let totalReseau = 0;
    let totalVE = 0;

    /* ──────────────────────  Parcours quotidien  ────────────────────── */
    dataPeriod.forEach(entry => {

        /* ----- Production (HC + HP) ----- */
        const prodHC = Number(entry.production?.energieHC ?? 0);
        const prodHP = Number(entry.production?.energieHP ?? 0);
        const production = prodHC + prodHP;

        /* ----- Consommation & Import (HC + HP) ----- */
        const consHC = Number(entry.consommation?.energieConsommeeHC ?? 0);
        const consHP = Number(entry.consommation?.energieConsommeeHP ?? 0);
        const consumption = consHC + consHP;

        const impHC = Number(entry.reseau?.energieImporteeHC ?? 0);
        const impHP = Number(entry.reseau?.energieImporteeHP ?? 0);
        const importNet = impHC + impHP;   // kWh achetés au réseau

        /* ----- Véhicule électrique (optionnel) ----- */
        const veHC = Number(entry.vehiculeElectrique?.energieHC ?? 0);
        const veHP = Number(entry.vehiculeElectrique?.energieHP ?? 0);
        const VE = veHC + veHP;

        /* ----- Auto‑consommation directe : min(production, consumption) ----- */
        const autoConsommation = Math.min(production, consumption);

        /* ----- Taux d’auto‑consommation (en %) ----- */
        const tauxAutoConso = consumption > 0
            ? (autoConsommation / consumption) * 100
            : 0;

        /* ----- Données batterie (SOC, SOH) ----- */
        const socMax = Number(entry.batterie?.socMax ?? 0);
        const socMin = Number(entry.batterie?.socMin ?? 0);
        const soh = Number(entry.batterie?.soh ?? 0);

        /* ──────────────────────  Stockage pour les graphiques (barres empilées) ─── */
        labels.push(entry.dateJour);
        dataAutoConsommation.push(Math.trunc(autoConsommation * 100) / 100);   // kWh
        dataReseau.push(Math.trunc(importNet * 100) / 100);                   // kWh
        dataVE.push(Math.trunc(VE * 100) / 100);                              // kWh

        /* ──────────────────────  Taux d’auto‑consommation (en %) ─────────── */
        dataTaux.push(Math.trunc(tauxAutoConso * 10) / 10);

        /* ──────────────────────  Batterie (SOC, SOH) ─────────────────────── */
        dataSOCMax.push(socMax);
        dataSOCMin.push(socMin);
        dataSOH.push(soh);

        /* ──────────────────────  Totaux pour le doughnut ------------------- */
        totalAutoConsommation += autoConsommation;
        totalReseau += importNet;
        totalVE += VE;
    });

    /* ──────────────────────  Mise à jour des graphiques  ────────────────────── */

    // Graphique : consommation journalière (PV → maison, réseau, VE)
    chartDailyConso.data.labels = labels;
    chartDailyConso.data.datasets[0].data = dataAutoConsommation;
    chartDailyConso.data.datasets[1].data = dataReseau;
    chartDailyConso.data.datasets[2].data = dataVE;
    chartDailyConso.update();

    // Graphique : taux d’auto‑consommation
    chartDailyAutoConso.data.labels = labels;
    chartDailyAutoConso.data.datasets[0].data = dataTaux;
    chartDailyAutoConso.update();

    // Graphique : origine de la consommation (doughnut)
    chartOriginConso.data.datasets[0].data = [
        Math.trunc(totalAutoConsommation * 100) / 100,
        Math.trunc(totalReseau * 100) / 100,
        Math.trunc(totalVE * 100) / 100
    ];
    chartOriginConso.update();

    // Graphique : SOC (max/min)
    chartBatterySOC.data.labels = labels;
    chartBatterySOC.data.datasets[0].data = dataSOCMax;   // max
    chartBatterySOC.data.datasets[1].data = dataSOCMin;   // min
    chartBatterySOC.update();

    // Graphique : SOH
    chartBatterySOH.data.labels = labels;
    chartBatterySOH.data.datasets[0].data = dataSOH;
    chartBatterySOH.update();
}

// Conso par Jour
const chartDailyConso = new Chart(document.getElementById('chart-conso-split'), {
    type: 'bar',
    data: {
        labels: [],
        datasets: [
            { label: 'Autoconsommation', data: [], backgroundColor: '#e0a100' },
            { label: 'Réseau', data: [], backgroundColor: '#b3402f' },
            { label: 'VE', data: [], backgroundColor: '#7c4dab' }
        ]
    },
    options: {
        responsive: true,
        maintainAspectRatio: false,
        plugins: {
            title: { display: true, text: 'Consommation par jour' },
            legend: { position: 'bottom' },
            tooltip: { callbacks: { label: (c) => `${c.dataset.label} : ${c.parsed.y.toFixed(1)} kWh` } }
        },
        scales: {
            x: { stacked: true, ticks: { maxTicksLimit: 6 } },
            y: { stacked: true, beginAtZero: true, title: { display: true, text: 'kWh' } }
        }
    }
});

// Conso couverte par AutoProd
const chartDailyAutoConso = new Chart(document.getElementById('chart-rate'), {
    type: 'line',
    data: {
        labels: [],
        datasets: [
            { label: 'Autoconsommation', data: [], borderColor: '#2a7d46', backgroundColor: '#2a7d46', borderWidth: 2, pointRadius: 0 }
        ]
    },
    options: {
        responsive: true,
        maintainAspectRatio: false,
        plugins: {
            title: { display: true, text: "Part de la consommation couverte par l'autoproduction" },
            legend: { display: false },
            tooltip: { callbacks: { label: (c) => `${c.parsed.y.toFixed(1)} %` } }
        },
        scales: {
            x: { ticks: { maxTicksLimit: 6 } },
            y: { min: 0, max: 100, title: { display: true, text: '%' } }
        }
    }
});

// Origine de la Consomation
const chartOriginConso = new Chart(document.getElementById('chart-mix-auto'), {
    type: 'doughnut',
    data: {
        labels: ['Autoconsommation', 'Réseau', 'VE'],
        datasets: [
            { data: [], backgroundColor: ['#e0a100', '#b3402f', '#7c4dab'] }
        ]
    },
    options: {
        responsive: true,
        maintainAspectRatio: false,
        cutout: '65%',
        plugins: {
            title: { display: true, text: 'Origine de la consommation' },
            legend: { position: 'right' },
            tooltip: { callbacks: { label: (c) => `${c.label} : ${c.parsed.toFixed(1)} kWh` } }
        }
    }
});

// Etat de charge de la batterie
const chartBatterySOC = new Chart(document.getElementById('chart-soc'), {
    type: 'line',
    data: {
        labels: [],
        datasets: [
            { label: 'SOC max', data: [], borderColor: '#2a7d46', backgroundColor: '#2a7d46', borderWidth: 2, pointRadius: 0 },
            { label: 'SOC min', data: [], borderColor: '#2b6cb0', backgroundColor: '#2b6cb0', borderWidth: 2, pointRadius: 0 }
        ]
    },
    options: {
        responsive: true,
        maintainAspectRatio: false,
        interaction: { mode: 'index', intersect: false },
        plugins: {
            title: { display: true, text: 'État de charge de la batterie (SOC)' },
            legend: { position: 'bottom' },
            tooltip: { callbacks: { label: (c) => `${c.dataset.label} : ${c.parsed.y.toFixed(0)} %` } }
        },
        scales: {
            x: { ticks: { maxTicksLimit: 6 } },
            y: { min: 0, max: 100, title: { display: true, text: '%' } }
        }
    }
});

// Etat de santé de la batterie
const chartBatterySOH = new Chart(document.getElementById('chart-soh'), {
    type: 'line',
    data: {
        labels: [],
        datasets: [
            { label: 'SOH', data: [], borderColor: '#2a7d46', backgroundColor: '#2a7d46', borderWidth: 2, pointRadius: 0 }
        ]
    },
    options: {
        responsive: true,
        maintainAspectRatio: false,
        plugins: {
            title: { display: true, text: 'Santé de la batterie (SOH)' },
            legend: { display: false },
            tooltip: { callbacks: { label: (c) => `${c.parsed.y.toFixed(1)} %` } }
        },
        scales: {
            x: { ticks: { maxTicksLimit: 6 } },
            y: { beginAtZero: false, title: { display: true, text: '%' } }
        }
    }
}); 
