import { Component } from '@angular/core';
import { Icon } from '../../../../shared/components/icon/icon';
import { Reveal } from '../../../../shared/directives/reveal';
import { IconName } from '../../../../shared/components/icon/icons';

@Component({
  selector: 'app-features',
  imports: [Icon, Reveal],
  templateUrl: './features.html',
  styleUrl: './features.scss',
})
export class Features {
  protected readonly features: { icon: IconName; title: string; text: string }[] = [
    { icon: 'file-text', title: 'Create Sale Bills', text: 'Generate neat, professional sale invoices in seconds without manual paperwork.' },
    { icon: 'users', title: 'Customer & Vendor Ledgers', text: 'Track transactions and real-time balances in one place.' },
    { icon: 'box', title: 'Manage Products/Services', text: 'Save your item catalog with custom pricing and units for quick one-click billing.' },
    { icon: 'percent', title: 'Automatic Bill Totals', text: 'Calculate item amounts and totals automatically, without calculator errors.' },
    { icon: 'file-text', title: 'Print & Share', text: 'Download individual bills as PDFs to print or send straight to customers on WhatsApp or any other app.' },
    { icon: 'bar-chart', title: 'Sales Reports', text: 'View your sales and track receivables effortlessly.' },
    { icon: 'shopping-bag', title: 'Purchase Reports', text: 'Log your supplier bills and track vendor payables effortlessly.' },
    { icon: 'arrow-up-down', title: 'Stock Reports', text: 'Track stock in, stock out and current balance for every product.' },
  ];
}
