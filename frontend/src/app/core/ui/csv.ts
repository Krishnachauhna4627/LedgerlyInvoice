import { exportAllowed } from './export-gate';

// One CSV cell. Text that a spreadsheet would run as a formula (starting with = + - @, a tab or a carriage return,
// e.g. a party named =HYPERLINK(...)) gets a leading ' so Excel / Sheets show it as text. Plain numbers, including
// negative amounts like -500.50, are left as they are. Cells with quotes, commas or line breaks are quoted.
export function csvCell(value: unknown): string {
  let text = value === null || value === undefined ? '' : String(value);
  if (/^[=+\-@\t\r]/.test(text) && !/^-?\d+(\.\d+)?$/.test(text)) text = `'${text}`;
  return /[",\n\r]/.test(text) ? `"${text.replace(/"/g, '""')}"` : text;
}

// Builds a CSV (Excel-friendly: UTF-8 BOM, quoted cells) and downloads it.
export function downloadCsv(filename: string, headers: string[], rows: (string | number | boolean | null | undefined)[][]): void {
  if (!exportAllowed()) return;
  const csv = [headers, ...rows].map((row) => row.map(csvCell).join(',')).join('\r\n');
  const url = URL.createObjectURL(new Blob(['\uFEFF', csv], { type: 'text/csv;charset=utf-8' }));
  const link = Object.assign(document.createElement('a'), { href: url, download: filename });
  link.click();
  URL.revokeObjectURL(url);
}
