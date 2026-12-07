/**
 * js/issuePolicy/utils/groupExcelExporter.js
 * Styled Group Insurance Excel exporter using xlsx-js-style (window.XLSX).
 *
 * Exact layout:
 * - Row 1 (A1:G1 merged): {DESTINATION} GROUP INSURANCE LIST (Bold, centred, #B4C6E7 fill, larger font)
 * - Row 2 (A2:G2 merged): CONTACT NO : {contact} EMAIL ID : {email} (Bold, centred, #B4C6E7 fill)
 * - Row 3 (A3:G3 merged): ADDRESS - {address} (Bold, centred, #B4C6E7 fill)
 * - Row 4 (A4:G4 merged): COVERAGE : {coverage} USD (Bold, centred, #B4C6E7 fill)
 * - Row 5 (A5:G5 merged): TRAVEL DATES - {start} TO {end} (Bold, centred, #FFC000 fill, larger font)
 * - Row 6 (A6:G6): NO | GIVEN NAME | SURNAME | DOB (DD/MM/YYYY) | GENDER | PASSPORT NO | NOMINEE NAME (#FFC000 fill)
 * - Row 7+: Auto-numbered traveller rows with thin borders and DOB stored as text (DD/MM/YYYY).
 */
import { getAgencyProfile } from '../../profileService.js';

const MONTHS_UPPER = ['JAN', 'FEB', 'MAR', 'APR', 'MAY', 'JUN', 'JUL', 'AUG', 'SEP', 'OCT', 'NOV', 'DEC'];

const THIN_BORDER = {
  top: { style: 'thin', color: { rgb: '000000' } },
  bottom: { style: 'thin', color: { rgb: '000000' } },
  left: { style: 'thin', color: { rgb: '000000' } },
  right: { style: 'thin', color: { rgb: '000000' } }
};

function parseIsoParts(dateStr) {
  const s = String(dateStr || '').trim();
  const m = s.match(/^(\d{4})-(\d{2})-(\d{2})$/);
  if (!m) return null;
  return {
    year: parseInt(m[1], 10),
    monthIdx: parseInt(m[2], 10) - 1,
    day: parseInt(m[3], 10),
    dayPad: m[3],
    monthPad: m[2]
  };
}

export function formatTravelDatesForExcel(startDate, endDate) {
  const s = parseIsoParts(startDate);
  const e = parseIsoParts(endDate);
  if (!s && !e) return 'TBD';
  if (s && !e) return `${s.dayPad} ${MONTHS_UPPER[s.monthIdx] || ''} ${s.year}`.trim();
  if (!s && e) return `${e.dayPad} ${MONTHS_UPPER[e.monthIdx] || ''} ${e.year}`.trim();

  const sMonth = MONTHS_UPPER[s.monthIdx] || '';
  const eMonth = MONTHS_UPPER[e.monthIdx] || '';
  if (s.year === e.year) {
    return `${s.dayPad} ${sMonth} TO ${e.dayPad} ${eMonth} ${s.year}`;
  }
  return `${s.dayPad} ${sMonth} ${s.year} TO ${e.dayPad} ${eMonth} ${e.year}`;
}

export function formatDobTextDmy(dobStr) {
  const s = String(dobStr || '').trim();
  if (!s) return '';
  const iso = s.match(/^(\d{4})[./-](\d{2})[./-](\d{2})$/);
  if (iso) return `${iso[3]}/${iso[2]}/${iso[1]}`;
  const dmy = s.match(/^(\d{2})[./-](\d{2})[./-](\d{4})$/);
  if (dmy) return `${dmy[1]}/${dmy[2]}/${dmy[3]}`;
  return s;
}

export function buildGroupExcelFilename(destination, startDate) {
  const rawDest = String(destination || '').trim() || 'Group';
  const cleanDest = rawDest
    .replace(/\s+/g, '_')
    .replace(/[^a-zA-Z0-9_-]/g, '');
  const cleanStart = String(startDate || '').trim().replace(/[^0-9-]/g, '') || new Date().toISOString().slice(0, 10);
  return `${cleanDest || 'Group'}_Group_Insurance_${cleanStart}.xlsx`;
}

export function exportStyledGroupExcel({ rows = [], header = {}, profile = null } = {}) {
  const XLSX = window.XLSX;
  if (!XLSX) {
    throw new Error('Excel styling library (xlsx-js-style) is not loaded.');
  }

  const prof = profile || getAgencyProfile();
  const destRaw = String(header.destination || '').trim();
  const destTitle = destRaw ? `${destRaw.toUpperCase()} GROUP INSURANCE LIST` : 'GROUP INSURANCE LIST';
  const contactNo = String(prof.contactNumber || '').trim();
  const emailId = String(prof.email || '').trim();
  const address = String(prof.address || '').trim();
  const coverageVal = String(header.coverage !== undefined && header.coverage !== '' ? header.coverage : 50000).trim();
  const startDate = String(header.startDate || '').trim();
  const endDate = String(header.endDate || '').trim();

  const row1Text = destTitle;
  const row2Text = `CONTACT NO : ${contactNo} EMAIL ID : ${emailId}`;
  const row3Text = `ADDRESS - ${address}`;
  const row4Text = `COVERAGE : ${coverageVal} USD`;
  const row5Text = `TRAVEL DATES - ${formatTravelDatesForExcel(startDate, endDate)}`;

  const colHeaders = [
    'NO',
    'GIVEN NAME',
    'SURNAME',
    'DOB (DD/MM/YYYY)',
    'GENDER',
    'PASSPORT NO',
    'NOMINEE NAME'
  ];

  const aoa = [
    [row1Text, '', '', '', '', '', ''],
    [row2Text, '', '', '', '', '', ''],
    [row3Text, '', '', '', '', '', ''],
    [row4Text, '', '', '', '', '', ''],
    [row5Text, '', '', '', '', '', ''],
    colHeaders
  ];

  const dataRows = rows.map((r, idx) => [
    idx + 1,
    String(r.givenNames || '').trim().toUpperCase(),
    String(r.surname || '').trim().toUpperCase(),
    formatDobTextDmy(r.dob),
    String(r.sex || '').trim().toUpperCase(),
    String(r.passportNumber || '').trim().toUpperCase(),
    String(r.nomineeName || r.nominee || '').trim().toUpperCase()
  ]);

  dataRows.forEach(dr => aoa.push(dr));

  const ws = XLSX.utils.aoa_to_sheet(aoa);

  // Merge A-G on rows 1..5 (0-indexed 0..4)
  ws['!merges'] = [0, 1, 2, 3, 4].map(r => ({
    s: { r, c: 0 },
    e: { r, c: 6 }
  }));

  const blueGreyFill = { fgColor: { rgb: 'B4C6E7' } };
  const orangeYellowFill = { fgColor: { rgb: 'FFC000' } };

  const titleStyleBlueLarge = {
    font: { name: 'Calibri', sz: 14, bold: true, color: { rgb: '000000' } },
    fill: blueGreyFill,
    alignment: { horizontal: 'center', vertical: 'center', wrapText: true },
    border: THIN_BORDER
  };

  const titleStyleBlue = {
    font: { name: 'Calibri', sz: 11, bold: true, color: { rgb: '000000' } },
    fill: blueGreyFill,
    alignment: { horizontal: 'center', vertical: 'center', wrapText: true },
    border: THIN_BORDER
  };

  const travelDatesStyle = {
    font: { name: 'Calibri', sz: 13, bold: true, color: { rgb: '000000' } },
    fill: orangeYellowFill,
    alignment: { horizontal: 'center', vertical: 'center', wrapText: true },
    border: THIN_BORDER
  };

  const colHeaderStyle = {
    font: { name: 'Calibri', sz: 11, bold: true, color: { rgb: '000000' } },
    fill: orangeYellowFill,
    alignment: { horizontal: 'center', vertical: 'center', wrapText: true },
    border: THIN_BORDER
  };

  const dataStyleDefault = {
    font: { name: 'Calibri', sz: 11, bold: false, color: { rgb: '000000' } },
    alignment: { horizontal: 'left', vertical: 'center' },
    border: THIN_BORDER
  };

  const dataStyleCenter = {
    font: { name: 'Calibri', sz: 11, bold: false, color: { rgb: '000000' } },
    alignment: { horizontal: 'center', vertical: 'center' },
    border: THIN_BORDER
  };

  // Apply styles across all 7 columns of rows 1..6
  for (let c = 0; c < 7; c++) {
    const setStyle = (r, style) => {
      const addr = XLSX.utils.encode_cell({ r, c });
      if (!ws[addr]) ws[addr] = { t: 's', v: '' };
      ws[addr].s = style;
    };
    setStyle(0, titleStyleBlueLarge);
    setStyle(1, titleStyleBlue);
    setStyle(2, titleStyleBlue);
    setStyle(3, titleStyleBlue);
    setStyle(4, travelDatesStyle);
    setStyle(5, colHeaderStyle);
  }

  // Apply styles & text formatting to data rows (row index 6+)
  for (let i = 0; i < dataRows.length; i++) {
    const r = 6 + i;
    for (let c = 0; c < 7; c++) {
      const addr = XLSX.utils.encode_cell({ r, c });
      if (!ws[addr]) ws[addr] = { t: 's', v: '' };

      // Force DOB (col 3) & Passport No (col 5) as text so Excel never auto-converts dates or drops zeros
      if (c === 3 || c === 5) {
        ws[addr].t = 's';
        ws[addr].z = '@';
        ws[addr].v = String(ws[addr].v || '');
      }

      if (c === 0 || c === 3 || c === 4 || c === 5) {
        ws[addr].s = dataStyleCenter;
      } else {
        ws[addr].s = dataStyleDefault;
      }
    }
  }

  // Compute column widths so nothing is cut off
  const minWidths = [6, 24, 18, 18, 10, 16, 22];
  const colWidths = colHeaders.map((hdr, cIdx) => {
    let maxLen = Math.max(hdr.length + 3, minWidths[cIdx]);
    for (const dr of dataRows) {
      const len = String(dr[cIdx] ?? '').length + 3;
      if (len > maxLen) maxLen = len;
    }
    return { wch: maxLen };
  });

  // Ensure total width accommodates merged rows 1-5 cleanly
  const totalWidth = colWidths.reduce((sum, w) => sum + w.wch, 0);
  const longestTitle = Math.max(row1Text.length, row2Text.length, row3Text.length, row4Text.length, row5Text.length) + 8;
  if (longestTitle > totalWidth) {
    const extra = Math.ceil((longestTitle - totalWidth) / 3);
    colWidths[1].wch += extra;
    colWidths[2].wch += extra;
    colWidths[6].wch += extra;
  }

  ws['!cols'] = colWidths;
  ws['!rows'] = [
    { hpt: 28 },
    { hpt: 22 },
    { hpt: 24 },
    { hpt: 22 },
    { hpt: 26 },
    { hpt: 24 },
    ...dataRows.map(() => ({ hpt: 20 }))
  ];

  const wb = XLSX.utils.book_new();
  XLSX.utils.book_append_sheet(wb, ws, 'Group Insurance List');

  const filename = buildGroupExcelFilename(destRaw, startDate);
  XLSX.writeFile(wb, filename);
  return filename;
}
