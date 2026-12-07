/**
 * quotation_app/tests/generate-golden.js
 * Generates golden test files from Node.js compare engine.
 */

const fs = require('fs');
const path = require('path');

const seedPath = path.join(__dirname, '..', 'sql', 'khanna-travels-seed-data.json');
const seedData = JSON.parse(fs.readFileSync(seedPath, 'utf8'));

const ALL_COVERAGE_AMOUNTS = [50000, 75000, 100000, 150000, 200000, 250000, 300000, 500000, 600000, 750000, 1000000];

function runCompare(body) {
  const {
    dob,
    departureDate,
    returnDate,
    region,
    coverage,
    customerName,
    travellingCountry,
    arrivalCountry,
    medicalOption,
    durationOption
  } = body;

  const destCountry = (travellingCountry || arrivalCountry || 'Worldwide').trim();
  let { age, travelDays } = body;

  if (departureDate && returnDate && dob) {
    const depDate = new Date(departureDate);
    const retDate = new Date(returnDate);
    const birthDate = new Date(dob);

    age = depDate.getFullYear() - birthDate.getFullYear();
    const mDiff = depDate.getMonth() - birthDate.getMonth();
    if (mDiff < 0 || (mDiff === 0 && depDate.getDate() < birthDate.getDate())) {
      age--;
    }

    const msPerDay = 1000 * 60 * 60 * 24;
    travelDays = Math.floor((retDate - depDate) / msPerDay) + 1;
  }

  const normalizedRegion = region.toLowerCase().includes('inc') ? 'Including' : 'Excluding';
  const numRequestedCoverage = coverage ? Number(coverage) : 50000;

  const companies = seedData.map((c, idx) => ({
    _id: c._id || `comp_${idx + 1}`,
    companyName: c.companyName,
    isActive: c.isActive !== false,
    plans: (c.plans || []).map((p, pIdx) => ({
      _id: p._id || `plan_${idx + 1}_${pIdx + 1}`,
      planName: p.planName,
      productLine: p.productLine,
      medicalCover: p.medicalCover,
      isActive: p.isActive !== false,
      rates: p.rates || []
    }))
  }));

  const totalCompaniesCount = companies.length;

  const groupedResults = {};
  ALL_COVERAGE_AMOUNTS.forEach(amt => {
    groupedResults[amt] = [];
  });

  const allMatchedPremiums = [];
  const matchedCompaniesSet = new Set();

  for (const company of companies) {
    if (company.isActive === false) continue;

    for (const plan of company.plans) {
      if (plan.isActive === false) continue;

      if (age > 70) {
        if (travelDays <= 30) {
          if (plan.planName && plan.planName.toLowerCase().includes('more than 30')) continue;
        } else {
          if (plan.planName && (plan.planName.toLowerCase().includes('within 30') || plan.planName.toLowerCase().includes('less than 30'))) continue;
        }

        if (medicalOption === 'with_medical') {
          const hasMed = plan.medicalCover === true || (plan.planName && plan.planName.toLowerCase().includes('with medical') && !plan.planName.toLowerCase().includes('without medical'));
          if (!hasMed) continue;
        } else if (medicalOption === 'without_medical') {
          const isWithout = plan.medicalCover === false || (plan.planName && plan.planName.toLowerCase().includes('without medical'));
          if (!isWithout) continue;
        }
      }

      for (const rate of (plan.rates || [])) {
        const rateIsInc = (rate.region || '').toLowerCase().includes('inc');
        const reqIsInc = normalizedRegion.toLowerCase().includes('inc');
        const matchesRegion = rate.region && (
          rate.region.trim().toLowerCase() === normalizedRegion.toLowerCase() ||
          rateIsInc === reqIsInc
        );
        if (
          matchesRegion &&
          age >= rate.ageFrom &&
          age <= rate.ageTo &&
          travelDays >= rate.daysFrom &&
          travelDays <= rate.daysTo
        ) {
          const resultItem = {
            companyId: company._id,
            companyName: company.companyName,
            planId: plan._id,
            planName: plan.planName,
            productLine: plan.productLine || '',
            medicalCover: plan.medicalCover !== undefined ? plan.medicalCover : false,
            coverage: rate.coverage,
            region: rate.region,
            premium: rate.premium,
            currency: rate.currency || 'INR',
            ageFrom: rate.ageFrom,
            ageTo: rate.ageTo,
            daysFrom: rate.daysFrom,
            daysTo: rate.daysTo,
            travelDays,
            age
          };

          if (!groupedResults[rate.coverage]) {
            groupedResults[rate.coverage] = [];
          }
          groupedResults[rate.coverage].push(resultItem);

          allMatchedPremiums.push(rate.premium);
          matchedCompaniesSet.add(company._id.toString());
        }
      }
    }
  }

  const coverageStats = {};
  const allCoverages = Array.from(new Set([...ALL_COVERAGE_AMOUNTS, ...Object.keys(groupedResults).map(Number)])).sort((a, b) => a - b);
  allCoverages.forEach(amt => {
    const list = groupedResults[amt] || [];
    list.sort((a, b) => {
      if (a.premium !== b.premium) {
        return a.premium - b.premium;
      }
      return (a.companyName || '').localeCompare(b.companyName || '');
    });
    if (list.length > 0) {
      list[0].isBestPrice = true;
    }

    const companiesInTier = new Set(list.map(i => i.companyId.toString()));
    coverageStats[amt] = {
      matchedPlansCount: list.length,
      matchedCompaniesCount: companiesInTier.size,
      unmatchedCompaniesCount: Math.max(0, totalCompaniesCount - companiesInTier.size)
    };
  });

  const lowestPremium = allMatchedPremiums.length > 0 ? Math.min(...allMatchedPremiums) : null;
  const highestPremium = allMatchedPremiums.length > 0 ? Math.max(...allMatchedPremiums) : null;
  const averagePremium = allMatchedPremiums.length > 0
    ? Math.round(allMatchedPremiums.reduce((a, b) => a + b, 0) / allMatchedPremiums.length)
    : null;

  const resultsSummary = {
    totalCompaniesMatched: matchedCompaniesSet.size,
    totalCompaniesAvailable: totalCompaniesCount,
    lowestPremium,
    highestPremium,
    averagePremium
  };

  const firstNonEmptyCoverage = allCoverages.find(amt => (groupedResults[amt] || []).length > 0) || 50000;
  const origCountry = (body.departureCountry || 'India').trim();

  const primaryResults = (groupedResults[numRequestedCoverage] && groupedResults[numRequestedCoverage].length > 0)
    ? groupedResults[numRequestedCoverage]
    : (groupedResults[firstNonEmptyCoverage] || []);

  return {
    customerName: customerName || '',
    dob: dob || '',
    age,
    departureCountry: origCountry,
    arrivalCountry: destCountry,
    travellingCountry: destCountry,
    departureDate: departureDate || '',
    returnDate: returnDate || '',
    travelDays,
    defaultActiveCoverage: firstNonEmptyCoverage,
    coverageRequested: numRequestedCoverage,
    region: normalizedRegion,
    medicalOption: medicalOption || 'all',
    durationOption: durationOption || 'all',
    resultsSummary,
    coverageStats,
    groupedResults,
    results: primaryResults
  };
}

const testCases = {
  'case1-adult-worldwide.json': {
    dob: '1992-05-15',
    departureDate: '2026-12-01',
    returnDate: '2026-12-15',
    region: 'Excluding',
    coverage: 100000,
    customerName: 'Aarav Sharma',
    departureCountry: 'India',
    arrivalCountry: 'United Kingdom',
    travellingCountry: 'United Kingdom',
    medicalOption: 'all',
    durationOption: 'all'
  },
  'case2-adult-usacanada.json': {
    dob: '1998-08-20',
    departureDate: '2026-12-01',
    returnDate: '2026-12-10',
    region: 'Including',
    coverage: 50000,
    customerName: 'Pooja Patel',
    departureCountry: 'India',
    arrivalCountry: 'United States',
    travellingCountry: 'United States',
    medicalOption: 'all',
    durationOption: 'all'
  },
  'case3-superage-short.json': {
    dob: '1952-03-10', // Age 74
    departureDate: '2026-12-01',
    returnDate: '2026-12-15', // 15 days <= 30 days
    region: 'Excluding',
    coverage: 50000,
    customerName: 'Kishore Khanna',
    departureCountry: 'India',
    arrivalCountry: 'Dubai',
    travellingCountry: 'Dubai',
    medicalOption: 'all',
    durationOption: 'all'
  },
  'case4-superage-long.json': {
    dob: '1952-03-10', // Age 74
    departureDate: '2026-12-01',
    returnDate: '2027-01-20', // 51 days > 30 days
    region: 'Excluding',
    coverage: 50000,
    customerName: 'Kishore Khanna',
    departureCountry: 'India',
    arrivalCountry: 'Dubai',
    travellingCountry: 'Dubai',
    medicalOption: 'all',
    durationOption: 'all'
  },
  'case5-superage-medical.json': {
    dob: '1950-01-01', // Age 76
    departureDate: '2026-12-01',
    returnDate: '2026-12-15',
    region: 'Excluding',
    coverage: 50000,
    customerName: 'Shanti Devi',
    departureCountry: 'India',
    arrivalCountry: 'Thailand',
    travellingCountry: 'Thailand',
    medicalOption: 'with_medical',
    durationOption: 'all'
  }
};

const goldenDir = path.join(__dirname, '..', '..', 'golden');
if (!fs.existsSync(goldenDir)) {
  fs.mkdirSync(goldenDir, { recursive: true });
}

for (const [filename, input] of Object.entries(testCases)) {
  const result = runCompare(input);
  const filePath = path.join(goldenDir, filename);
  fs.writeFileSync(filePath, JSON.stringify({ input, expected: result }, null, 2), 'utf8');
  console.log(`Generated golden test file: ${filename}`);
}

console.log('Golden test generation complete!');
