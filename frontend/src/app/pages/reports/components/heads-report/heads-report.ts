import { Component, computed, inject, input, signal } from '@angular/core';
import { takeUntilDestroyed, toObservable } from '@angular/core/rxjs-interop';
import { RouterLink } from '@angular/router';
import { catchError, of, switchMap, tap } from 'rxjs';
import { toApiError } from '../../../../core/api/api-error';
import { HeadTotal, HeadsReport as Report } from '../../../../core/data/models';
import { ReportService } from '../../../../core/data/report.service';
import { downloadCsv } from '../../../../core/ui/csv';
import { InrPipe } from '../../../../shared/pipes/inr.pipe';

// "Expenses & Income": what was paid to each expense head and received from each income head in the period,
// each head linking to its ledger. Heads are created from Add Party (type Expense / Income head).
@Component({
  selector: 'app-heads-report',
  imports: [InrPipe, RouterLink],
  templateUrl: './heads-report.html',
  styleUrl: './heads-report.scss',
})
export class HeadsReport {
  private readonly reports = inject(ReportService);

  // 'YYYY-MM-DD' or '' (no limit on that side), as on the Reports page.
  readonly from = input('');
  readonly to = input('');

  protected readonly report = signal<Report | null>(null);
  protected readonly loading = signal(true);
  protected readonly error = signal<string | null>(null);
  protected readonly hasHeads = computed(() => !!this.report() && (this.report()!.expenses.length > 0 || this.report()!.income.length > 0));

  private readonly range = computed(() => ({ from: this.from() || undefined, to: this.to() || undefined }));

  constructor() {
    toObservable(this.range)
      .pipe(
        tap(() => {
          this.loading.set(true);
          this.error.set(null);
        }),
        switchMap((range) =>
          range.from && range.to && range.from > range.to
            ? of(null)
            : this.reports.heads(range).pipe(
                catchError((err: unknown) => {
                  this.error.set(toApiError(err).message);
                  return of(null);
                }),
              ),
        ),
        takeUntilDestroyed(),
      )
      .subscribe((report) => {
        this.report.set(report);
        this.loading.set(false);
      });
  }

  protected exportCsv(): void {
    const r = this.report();
    if (!r) return;
    const rows = (type: string, list: HeadTotal[]) => list.map((h) => [type, h.name, h.count, h.amount]);
    downloadCsv(`expenses-income-${this.from() || 'start'}-to-${this.to() || 'today'}.csv`, ['Type', 'Head', 'Entries', 'Amount'], [
      ...rows('Expense', r.expenses),
      ['', 'Total expenses', '', r.totals.expenses],
      ...rows('Income', r.income),
      ['', 'Total income', '', r.totals.income],
      ['', 'Net (income − expenses)', '', r.totals.net],
    ]);
  }
}
