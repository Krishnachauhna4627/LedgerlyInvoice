import { Component } from '@angular/core';
import { PREVIEW_TREND, PREVIEW_TREND_TOP } from '../product-preview/preview-data';

// Mockup of the dashboard's full-width "Sales vs purchases" bar chart.
@Component({
  selector: 'app-preview-charts',
  templateUrl: './preview-charts.html',
  styleUrl: './preview-charts.scss',
})
export class PreviewCharts {
  protected readonly trend = PREVIEW_TREND.map((m) => ({
    ...m,
    salesPct: (m.sales / PREVIEW_TREND_TOP) * 100,
    purchasesPct: (m.purchases / PREVIEW_TREND_TOP) * 100,
  }));
  protected readonly ticks = ['₹250k', '₹125k', '₹0'];
}
