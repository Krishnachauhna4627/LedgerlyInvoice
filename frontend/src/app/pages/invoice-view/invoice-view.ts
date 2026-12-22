import { HttpErrorResponse } from '@angular/common/http';
import { Location } from '@angular/common';
import { Component, inject, signal } from '@angular/core';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { toApiError } from '../../core/api/api-error';
import { Invoice } from '../../core/data/models';
import { createInvoicePdf } from '../../core/invoices/invoice-pdf';
import { InvoiceService } from '../../core/invoices/invoice.service';
import { openPdfInNewTab, sharePdf } from '../../core/pdf/open-pdf';
import { ToastService } from '../../core/ui/toast.service';
import { Icon } from '../../shared/components/icon/icon';
import { InvoiceDocument } from '../../shared/components/invoice-document/invoice-document';
import { Modal } from '../../shared/components/modal/modal';
import { PageHeader } from '../../shared/components/page-header/page-header';
import { ReceiptForm } from '../../shared/components/receipt-form/receipt-form';
import { StatusBadge } from '../../shared/components/status-badge/status-badge';
import { InrPipe } from '../../shared/pipes/inr.pipe';
import { exportAllowed } from '../../core/ui/export-gate';
import { parseRouteId } from '../../core/ui/route-id';

// /invoices/:id — the printable invoice plus actions (edit, duplicate, record receipt, ledger, print, PDF, delete).
@Component({
  selector: 'app-invoice-view-page',
  imports: [RouterLink, Icon, InvoiceDocument, Modal, PageHeader, StatusBadge, InrPipe, ReceiptForm],
  templateUrl: './invoice-view.html',
  styleUrl: './invoice-view.scss',
})
export class InvoiceView {
  private readonly invoices = inject(InvoiceService);
  private readonly router = inject(Router);
  private readonly toast = inject(ToastService);
  private readonly location = inject(Location);
  // 0 (an id that never exists) for anything that isn't a plain positive number, e.g. /1e1 or /0x1, so the page
  // shows "not found" instead of opening another record.
  private readonly id = parseRouteId(inject(ActivatedRoute).snapshot.paramMap.get('id')) ?? 0;
  // Page we came from inside the app (null when opened directly), read while this navigation is in progress.
  private readonly cameFrom = this.router.currentNavigation()?.previousNavigation?.finalUrl?.toString() ?? null;

  protected readonly invoice = signal<Invoice | null>(null);
  protected readonly loadError = signal<string | null>(null);
  protected readonly busy = signal(false);
  protected readonly confirmDelete = signal(false);
  protected readonly receiptOpen = signal(false);
  protected readonly pdfBusy = signal(false);

  constructor() {
    this.load();
  }

  // Back to the previous page (list, ledger, dashboard…); straight after saving in the editor, or when the
  // invoice was opened directly, go to the invoice list instead of back into the form.
  protected back(): void {
    const fromEditor = !!this.cameFrom && /^\/invoices\/(new|\d+\/edit)/.test(this.cameFrom);
    if (this.cameFrom && !fromEditor) {
      this.location.back();
    } else {
      this.router.navigateByUrl('/invoices');
    }
  }

  private load(): void {
    this.invoices.get(this.id).subscribe({
      next: (invoice) => this.invoice.set(invoice),
      error: (err: unknown) =>
        this.loadError.set(err instanceof HttpErrorResponse && err.status === 404 ? "This invoice doesn't exist." : toApiError(err).message),
    });
  }

  // Receipts settle the customer's oldest invoices first; reload to show this one's new status.
  protected onReceiptSaved(): void {
    this.receiptOpen.set(false);
    this.load();
  }

  protected print(): void {
    if (!exportAllowed()) return;
    window.print();
  }

  // Makes a real PDF and opens it in a new tab (works on phones, where printing often doesn't).
  protected async openPdf(): Promise<void> {
    const inv = this.invoice();
    if (!inv || this.pdfBusy()) return;
    this.pdfBusy.set(true);

    try {
      await openPdfInNewTab(() => createInvoicePdf(inv), `Invoice-${inv.invoiceNumber}`);
    } catch (err) {
      console.error('Open PDF failed', err);
      this.toast.error('Could not make the PDF. Please try again.');
    } finally {
      this.pdfBusy.set(false);
    }
  }

  // Sends the invoice as a PDF file via the phone's share sheet (WhatsApp, email…), or downloads it on desktop.
  protected async sharePdf(): Promise<void> {
    const inv = this.invoice();
    if (!inv || this.pdfBusy()) return;
    this.pdfBusy.set(true);
    try {
      const result = await sharePdf(() => createInvoicePdf(inv), `Invoice-${inv.invoiceNumber}`, `Invoice ${inv.invoiceNumber}`);
      if (result === 'downloaded') this.toast.success('PDF downloaded. Attach it to your email or chat to send it.');
    } catch (err) {
      console.error('Share PDF failed', err);
      this.toast.error('Could not make the PDF. Please try again.');
    } finally {
      this.pdfBusy.set(false);
    }
  }

  protected delete(): void {
    if (this.busy()) return;
    this.busy.set(true);
    const number = this.invoice()?.invoiceNumber;
    this.invoices.delete(this.id).subscribe({
      next: () => {
        this.toast.success(`Invoice ${number} deleted.`);
        this.router.navigateByUrl('/invoices');
      },
      error: (err: unknown) => {
        this.busy.set(false);
        this.confirmDelete.set(false);
        this.toast.error(toApiError(err).message);
      },
    });
  }
}
