import { shiftMonth, type Loan, type LoanCalculationMode } from '@/types/ledger';

/**
 * Browser-side mirror of LoanService's schedule maths, used only for live previews before
 * saving. The server recalculates and stores the authoritative figures.
 */

export interface LoanBaseline {
    monthlyCents: number;
    finalCents: number;
    totalPayableCents: number;
    totalInterestCents: number;
}

export interface LoanScheduleEntry {
    monthYear: string;
    installmentNumber: number;
    scheduledCents: number;
    extraCents: number;
    endingBalanceCents: number;
}

export const LOAN_MODE_LABELS: Record<LoanCalculationMode, string> = {
    monthly_amount: 'By monthly amount',
    flat_rate: 'Flat rate (% p.a.)',
    reducing_balance: 'Reducing balance (% p.a.)',
};

function monthlyInterestCents(balanceCents: number, rateBps: number): number {
    return rateBps > 0 ? Math.round((balanceCents * rateBps) / 120000) : 0;
}

function equalSplit(principalCents: number, termMonths: number): LoanBaseline {
    const monthlyCents = Math.floor(principalCents / termMonths);

    return {
        monthlyCents,
        finalCents: principalCents - monthlyCents * (termMonths - 1),
        totalPayableCents: principalCents,
        totalInterestCents: 0,
    };
}

/** Baseline installment figures, or null while the inputs are incomplete or impossible. */
export function loanBaseline(
    principalCents: number,
    termMonths: number,
    mode: LoanCalculationMode,
    rateBps: number | null,
    monthlyPaymentCents: number | null,
): LoanBaseline | null {
    if (!Number.isFinite(principalCents) || principalCents <= 0 || !Number.isInteger(termMonths) || termMonths < 1 || termMonths > 600) {
        return null;
    }

    const rate = Math.max(0, rateBps ?? 0);

    if (mode === 'monthly_amount') {
        if (!monthlyPaymentCents || monthlyPaymentCents <= 0) {
            return equalSplit(principalCents, termMonths);
        }

        const totalPayableCents = monthlyPaymentCents * termMonths;

        return totalPayableCents < principalCents
            ? null
            : { monthlyCents: monthlyPaymentCents, finalCents: monthlyPaymentCents, totalPayableCents, totalInterestCents: totalPayableCents - principalCents };
    }

    if (mode === 'flat_rate') {
        const totalInterestCents = Math.round((principalCents * rate * termMonths) / 120000);
        const totalPayableCents = principalCents + totalInterestCents;
        const monthlyCents = Math.floor(totalPayableCents / termMonths);

        return { monthlyCents, finalCents: totalPayableCents - monthlyCents * (termMonths - 1), totalPayableCents, totalInterestCents };
    }

    if (rate === 0) {
        return equalSplit(principalCents, termMonths);
    }

    const monthlyRate = rate / 10000 / 12;
    const growth = (1 + monthlyRate) ** termMonths;
    const monthlyCents = Math.round((principalCents * monthlyRate * growth) / (growth - 1));
    let balance = principalCents;
    let totalPayableCents = 0;
    let finalCents = 0;

    for (let installment = 1; installment <= termMonths && balance > 0; installment++) {
        const interest = monthlyInterestCents(balance, rate);
        const due = balance + interest;
        const payment = installment === termMonths ? due : Math.min(due, monthlyCents);
        balance = Math.max(0, balance - Math.max(0, payment - interest));
        totalPayableCents += payment;
        finalCents = payment;
    }

    return { monthlyCents, finalCents, totalPayableCents, totalInterestCents: totalPayableCents - principalCents };
}

/** Month-by-month schedule for a saved loan, with extra payments keyed by YYYY-MM. */
export function simulateLoan(loan: Loan, extraByMonth: Record<string, number>): LoanScheduleEntry[] {
    const isReducing = loan.calculation_mode === 'reducing_balance';
    const rate = Math.max(0, loan.interest_rate_bps ?? 0);
    let balance = isReducing ? loan.principal_cents : loan.total_payable_cents;
    const entries: LoanScheduleEntry[] = [];

    for (let installment = 1; installment <= loan.term_months && balance > 0; installment++) {
        const monthYear = shiftMonth(loan.start_month_year, installment - 1);
        const isFinal = installment === loan.term_months;
        let scheduledCents: number;

        if (isReducing) {
            const interest = monthlyInterestCents(balance, rate);
            const due = balance + interest;
            scheduledCents = isFinal ? due : Math.min(due, loan.monthly_payment_cents);
            balance = Math.max(0, balance - Math.max(0, scheduledCents - interest));
        } else {
            scheduledCents = isFinal ? balance : Math.min(balance, loan.monthly_payment_cents);
            balance -= scheduledCents;
        }

        const extraCents = Math.min(balance, extraByMonth[monthYear] ?? 0);
        balance -= extraCents;
        entries.push({ monthYear, installmentNumber: installment, scheduledCents, extraCents, endingBalanceCents: balance });
    }

    return entries;
}

/** Saved extra payments grouped by month, optionally with one more proposed payment added. */
export function extraPaymentsByMonth(loan: Loan, proposed?: { monthYear: string; amountCents: number }): Record<string, number> {
    const totals: Record<string, number> = {};

    for (const payment of loan.extra_payments) {
        totals[payment.payment_month_year] = (totals[payment.payment_month_year] ?? 0) + payment.amount_cents;
    }

    if (proposed && proposed.amountCents > 0) {
        totals[proposed.monthYear] = (totals[proposed.monthYear] ?? 0) + proposed.amountCents;
    }

    return totals;
}

/** Percentage (0–100) of the projected installments already completed. */
export function loanProgressPercent(loan: Loan): number {
    return loan.projected_total_installments > 0 ? Math.min(100, Math.round((loan.installments_completed / loan.projected_total_installments) * 100)) : 0;
}

/** "3.50" from 350 basis points. */
export function formatRateBps(rateBps: number | null): string {
    return ((rateBps ?? 0) / 100).toFixed(2);
}
