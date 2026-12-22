// Downloads (CSV), PDFs and printing are a paid-plan feature: the Free plan has none (Plan.canExport).
// SubscriptionService installs the check when the app starts; until then everything is allowed.
// downloadCsv(), openPdfInNewTab() and sharePdf() ask it themselves; print buttons call exportAllowed() first.
let check: () => boolean = () => true;

export function setExportCheck(fn: () => boolean): void {
  check = fn;
}

// False (after telling the user and opening the plans page) when the company's plan has no downloads.
export function exportAllowed(): boolean {
  return check();
}
