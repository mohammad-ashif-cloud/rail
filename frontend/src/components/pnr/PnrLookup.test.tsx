import { act, fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const post = vi.hoisted(() => vi.fn());
vi.mock('@/lib/api/client', () => ({ api: { post } }));

import { PnrLookup } from './PnrLookup';

const status = {
  data: {
    train: { number: '90001', name: 'Test Express', source: { code: 'TAAA', name: 'Test A' }, destination: { code: 'TCCC', name: 'Test C' }, boarding: { code: 'TAAA', name: 'Test A' }, reserved_to: { code: 'TCCC', name: 'Test C' } },
    journey: { date: '2026-11-09', class: '3A', quota: 'GN', fare: '1000' },
    chart: { prepared: false, status: 'Chart Not Prepared' },
    passengers: [{ number: 1, booking_status: 'GNWL 12', current_status: 'RAC 3', coach: null, berth: null, berth_type: null, confirmed: false, rac: true, waitlisted: false, cancelled: false }],
  },
  meta: { status: 'ok', provider: { key: 'railradar', name: 'RailRadar API', is_demo: false }, fetched_at: null, notice: 'PNR notice.', verified_mapping: false, message: null },
};

beforeEach(() => {
  post.mockReset();
  window.history.replaceState(null, '', '/pnr');
});

describe('PnrLookup', () => {
  it('only accepts 10 digits and posts the PNR in the body', async () => {
    post.mockResolvedValueOnce({ data: status });
    render(<PnrLookup />);
    const input = screen.getByLabelText('10-digit PNR');
    const button = screen.getByRole('button', { name: 'Check' });

    fireEvent.change(input, { target: { value: '12345' } });
    expect(button).toBeDisabled();
    fireEvent.change(input, { target: { value: '9000 000 001' } });
    expect(button).toBeEnabled();

    await act(async () => fireEvent.click(button));
    expect(post).toHaveBeenCalledWith('/pnr', { pnr: '9000000001' }, expect.anything());
    expect(window.location.href).not.toContain('9000000001');
    expect(screen.getByText('RAC 3')).toBeInTheDocument();
    expect(screen.getByText('Chart Not Prepared')).toBeInTheDocument();
  });

  it('offers a confirmation estimate for RAC/waitlist and clears everything', async () => {
    post.mockResolvedValueOnce({ data: status }).mockResolvedValueOnce({
      data: { data: { probability: 0.85, summary: 'High chance of confirmation (85%)', trends: [] }, meta: { ...status.meta, notice: 'Estimate notice.' } },
    });
    render(<PnrLookup />);
    fireEvent.change(screen.getByLabelText('10-digit PNR'), { target: { value: '9000000001' } });
    await act(async () => fireEvent.click(screen.getByRole('button', { name: 'Check' })));

    await act(async () => fireEvent.click(screen.getByRole('button', { name: /confirmation chance/i })));
    expect(post).toHaveBeenLastCalledWith('/pnr/prediction', { pnr: '9000000001' });
    expect(screen.getByText('High chance of confirmation (85%)')).toBeInTheDocument();

    fireEvent.click(screen.getByRole('button', { name: 'Clear' }));
    expect(screen.getByLabelText('10-digit PNR')).toHaveValue('');
    expect(screen.queryByText('RAC 3')).not.toBeInTheDocument();
  });

  it('shows the provider message when there is no record', async () => {
    post.mockResolvedValueOnce({ data: { data: null, meta: { ...status.meta, status: 'not_found', message: 'RailRadar has no data for this request.' } } });
    render(<PnrLookup />);
    fireEvent.change(screen.getByLabelText('10-digit PNR'), { target: { value: '9000000001' } });
    await act(async () => fireEvent.click(screen.getByRole('button', { name: 'Check' })));
    expect(screen.getByText('RailRadar has no data for this request.')).toBeInTheDocument();
  });
});
