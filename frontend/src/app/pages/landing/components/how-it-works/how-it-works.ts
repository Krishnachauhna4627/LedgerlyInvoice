import { Component } from '@angular/core';
import { Icon } from '../../../../shared/components/icon/icon';
import { Reveal } from '../../../../shared/directives/reveal';
import { IconName } from '../../../../shared/components/icon/icons';

@Component({
  selector: 'app-how-it-works',
  imports: [Icon, Reveal],
  templateUrl: './how-it-works.html',
  styleUrl: './how-it-works.scss',
})
export class HowItWorks {
  protected readonly steps: { icon: IconName; title: string; text: string }[] = [
    { icon: 'building', title: 'Set up your business', text: 'Add your business name, logo, and contact details once.' },
    { icon: 'file-text', title: 'Create invoices', text: 'Add customers, products/services and generate invoices instantly.' },
    { icon: 'bar-chart', title: 'Track and export', text: 'View reports and export to PDF or Excel.' },
  ];
}
