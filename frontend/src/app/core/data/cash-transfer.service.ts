import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { Observable } from 'rxjs';
import { CashTransfer, CashTransferInput } from './models';

// Cash deposited into / withdrawn from a bank, and bank-to-bank transfers (/api/cash-transfers).
@Injectable({ providedIn: 'root' })
export class CashTransferService {
  private readonly http = inject(HttpClient);

  list(range: { from?: string; to?: string } = {}): Observable<CashTransfer[]> {
    const params = Object.fromEntries(Object.entries(range).filter(([, value]) => !!value)) as Record<string, string>;
    return this.http.get<CashTransfer[]>('/api/cash-transfers', { params });
  }

  nextNumber(): Observable<{ transferNumber: string }> {
    return this.http.get<{ transferNumber: string }>('/api/cash-transfers/next-number');
  }

  create(input: CashTransferInput): Observable<CashTransfer> {
    return this.http.post<CashTransfer>('/api/cash-transfers', input);
  }

  update(id: number, input: CashTransferInput): Observable<CashTransfer> {
    return this.http.put<CashTransfer>(`/api/cash-transfers/${id}`, input);
  }

  delete(id: number): Observable<void> {
    return this.http.delete<void>(`/api/cash-transfers/${id}`);
  }
}
