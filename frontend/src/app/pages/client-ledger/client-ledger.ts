import { Component, computed, inject, signal } from '@angular/core';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { toApiError } from '../../core/api/api-error';
import { ClientService } from '../../core/data/client.service';
import { CompanyService } from '../../core/data/company.service';
import { Company, Ledger } from '../../core/data/models';
import { ledgerAccount, ledgerEntryType } from '../../core/ledger/ledger-labels';
import { createLedgerPdf } from '../../core/ledger/ledger-pdf';
import { openPdfInNewTab, sharePdf } from '../../core/pdf/open-pdf';
import { ToastService } from '../../core/ui/toast.service';
import { downloadCsv } from '../../core/ui/csv';
import { financialYear, formatDmy } from '../../core/ui/dates';
import { Icon } from '../../shared/components/icon/icon';
import { Modal } from '../../shared/components/modal/modal';
import { PageHeader } from '../../shared/components/page-header/page-header';
import { ReceiptForm } from '../../shared/components/receipt-form/receipt-form';
import { BalancePipe } from '../../shared/pipes/balance.pipe';
import { InrPipe } from '../../shared/pipes/inr.pipe';
import { LedgerDocument } from './components/ledger-document/ledger-document';
import { exportAllowed } from '../../core/ui/export-gate';
import { parseRouteId } from '../../core/ui/route-id';

// /clients/:id — one party's account ledger: sales, receipts, purchases, payments and the balance, date-wise.
@Component({
  selector: 'app-client-ledger-page',
  imports: [PageHeader, Icon, Modal, ReceiptForm, InrPipe, BalancePipe, RouterLink, LedgerDocument],
  templateUrl: './client-ledger.html',
  styleUrl: './client-ledger.scss',
})
export class ClientLedger {
  private readonly clients = inject(ClientService);
  private readonly toast = inject(ToastService);
  // 0 (an id that never exists) for anything that isn't a plain positive number, e.g. /1e1 or /0x1, so the page
  // shows "not found" instead of opening another record.
  private readonly id = parseRouteId(inject(ActivatedRoute).snapshot.paramMap.get('id')) ?? 0;

  protected readonly ledger = signal<Ledger | null>(null);
  protected readonly company = signal<Company | null>(null);
  protected readonly loading = signal(true);
  protected readonly loadError = signal<string | null>(null);
  protected readonly receiptOpen = signal(false);
  protected readonly pdfBusy = signal(false);

  // The period starts as the current financial year (1 April – 31 March).
  protected readonly from = signal(financialYear().from);
  protected readonly to = signal(financialYear().to);
  protected readonly rangeInvalid = computed(() => !!this.from() && !!this.to() && this.from() > this.to());

  // Prefill for "Record Receipt": whatever the customer currently owes.
  protected readonly dueAmount = computed(() => Math.max(this.ledger()?.client.closingBalance ?? 0, 0) || null);

  constructor() {
    inject(CompanyService)
      .get()
      .subscribe({ next: (company) => this.company.set(company) });
    this.load();
  }

  protected load(): void {
    if (this.rangeInvalid()) return;
    this.loading.set(true);
    this.loadError.set(null);
    this.clients.ledger(this.id, { ...(this.from() && { from: this.from() }), ...(this.to() && { to: this.to() }) }).subscribe({
      next: (ledger) => {
        this.ledger.set(ledger);
        this.loading.set(false);
      },
      error: (err: unknown) => {
        this.loadError.set(toApiError(err).message);
        this.loading.set(false);
      },
    });
  }

  protected setDate(name: 'from' | 'to', value: string): void {
    this[name].set(value);
    this.load();
  }

  protected onReceiptSaved(): void {
    this.receiptOpen.set(false);
    this.load();
  }

  protected print(): void {
    if (!exportAllowed()) return;
    window.print();
  }

  // Makes a real PDF of the ledger and opens it in a new tab (works on phones, where printing often doesn't).
  protected async openPdf(): Promise<void> {
    const ledger = this.ledger();
    if (!ledger || this.pdfBusy()) return;
    this.pdfBusy.set(true);
    try {
      await openPdfInNewTab(() => createLedgerPdf(ledger, this.company()), `Ledger-${ledger.client.name}`);
    } catch (err) {
      console.error('Open PDF failed', err);
      this.toast.error('Could not make the PDF. Please try again.');
    } finally {
      this.pdfBusy.set(false);
    }
  }

  // Sends the ledger as a PDF file via the phone's share sheet (WhatsApp, email…), or downloads it on desktop.
  protected async sharePdf(): Promise<void> {
    const ledger = this.ledger();
    if (!ledger || this.pdfBusy()) return;
    this.pdfBusy.set(true);
    try {
      const result = await sharePdf(() => createLedgerPdf(ledger, this.company()), `Ledger-${ledger.client.name}`, `Ledger – ${ledger.client.name}`);
      if (result === 'downloaded') this.toast.success('PDF downloaded. Attach it to your email or chat to send it.');
    } catch (err) {
      console.error('Share PDF failed', err);
      this.toast.error('Could not make the PDF. Please try again.');
    } finally {
      this.pdfBusy.set(false);
    }
  }

  protected exportCsv(): void {
    const l = this.ledger();
    if (!l) return;
    const drCr = (n: number) => (n > 0 ? 'Dr' : n < 0 ? 'Cr' : '');
    downloadCsv(
      `ledger-${l.client.name.replace(/[^\w]+/g, '-').toLowerCase()}.csv`,
      ['Date', 'Type', 'Vch/Bill No', 'Account', 'Debit', 'Credit', 'Balance', 'Dr/Cr', 'Short Narration'],
      [
        ['', 'Opening', '', '', '', '', Math.abs(l.openingBalance), drCr(l.openingBalance), ''],
        ...l.entries.map((e) => [
          formatDmy(e.date),
          ledgerEntryType(e),
          e.number,
          ledgerAccount(e, this.company()),
          e.debit || '',
          e.credit || '',
          Math.abs(e.balance),
          drCr(e.balance),
          e.reference,
        ]),
        ['', '', 'Total', '', '', l.totals.debit, l.totals.credit, '', '', ''],
        ['', '', 'Closing', '', '', '', '', Math.abs(l.totals.closingBalance), drCr(l.totals.closingBalance), ''],
      ],
    );
  }
}
