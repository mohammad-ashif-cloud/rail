import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { DatePicker } from './DatePicker';

const TODAY = '2026-11-02';

function setup(value = TODAY) {
  const onChange = vi.fn();
  render(<DatePicker value={value} onChange={onChange} today={TODAY} label="Journey start date" />);
  const trigger = screen.getByRole('button', { name: /journey start date/i });
  return { onChange, trigger, open: () => fireEvent.click(trigger) };
}

const grid = () => screen.getByRole('grid');

describe('DatePicker', () => {
  it('shows the selected date as DD MMM YYYY and opens and closes', () => {
    const { trigger, open } = setup();
    expect(trigger).toHaveTextContent('02 Nov 2026');
    expect(trigger).toHaveAttribute('aria-expanded', 'false');
    open();
    expect(screen.getByRole('dialog', { name: /journey start date/i })).toBeInTheDocument();
    expect(trigger).toHaveAttribute('aria-expanded', 'true');
    fireEvent.click(screen.getByRole('button', { name: 'Close' }));
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
  });

  it('closes on Escape and on an outside click', () => {
    const { open, trigger } = setup();
    open();
    fireEvent.keyDown(grid(), { key: 'Escape' });
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    expect(trigger).toHaveFocus();
    open();
    fireEvent.pointerDown(document.body);
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
  });

  it('highlights today and the selected date', () => {
    const { open } = setup('2026-11-10');
    open();
    const today = screen.getByRole('button', { name: 'Monday, 2 November 2026 (today)' });
    expect(today).toHaveAttribute('aria-current', 'date');
    expect(today).toHaveAttribute('data-today');
    expect(screen.getByRole('button', { name: 'Tuesday, 10 November 2026' })).toHaveAttribute('data-selected');
  });

  it('navigates to the previous and next month', () => {
    const { open } = setup();
    open();
    expect(grid()).toHaveAccessibleName('November 2026');
    fireEvent.click(screen.getByRole('button', { name: 'Next month' }));
    expect(grid()).toHaveAccessibleName('December 2026');
    fireEvent.click(screen.getByRole('button', { name: 'Previous month' }));
    fireEvent.click(screen.getByRole('button', { name: 'Previous month' }));
    expect(grid()).toHaveAccessibleName('October 2026');
  });

  it('changes month and year from the selects', () => {
    const { open } = setup();
    open();
    fireEvent.change(screen.getByLabelText('Year'), { target: { value: '2025' } });
    fireEvent.change(screen.getByLabelText('Month'), { target: { value: '0' } });
    expect(grid()).toHaveAccessibleName('January 2025');
  });

  it('selects past and future dates (no window based on today)', () => {
    const { onChange, open } = setup();
    open();
    fireEvent.change(screen.getByLabelText('Year'), { target: { value: '2024' } });
    fireEvent.click(screen.getByRole('button', { name: 'Saturday, 2 November 2024' }));
    expect(onChange).toHaveBeenLastCalledWith('2024-11-02');

    open();
    fireEvent.change(screen.getByLabelText('Year'), { target: { value: '2027' } });
    fireEvent.click(screen.getByRole('button', { name: 'Tuesday, 2 November 2027' }));
    expect(onChange).toHaveBeenLastCalledWith('2027-11-02');
  });

  it('jumps back with the Today shortcut', () => {
    const { onChange, open } = setup('2026-05-20');
    open();
    fireEvent.click(screen.getByRole('button', { name: 'Today' }));
    expect(onChange).toHaveBeenCalledWith(TODAY);
  });

  it('does not report a change when the same date is picked again', () => {
    const { onChange, open } = setup();
    open();
    fireEvent.click(screen.getByRole('button', { name: 'Monday, 2 November 2026 (today)' }));
    expect(onChange).not.toHaveBeenCalled();
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
  });

  it('is keyboard operable: arrows, PageUp/PageDown and Home/End move focus', () => {
    const { onChange, open } = setup();
    open();
    const focused = () => document.activeElement as HTMLElement;
    expect(focused()).toHaveAttribute('data-iso', '2026-11-02');
    fireEvent.keyDown(grid(), { key: 'ArrowRight' });
    expect(focused()).toHaveAttribute('data-iso', '2026-11-03');
    fireEvent.keyDown(grid(), { key: 'ArrowDown' });
    expect(focused()).toHaveAttribute('data-iso', '2026-11-10');
    fireEvent.keyDown(grid(), { key: 'PageDown' });
    expect(focused()).toHaveAttribute('data-iso', '2026-12-10');
    fireEvent.keyDown(grid(), { key: 'PageUp', shiftKey: true });
    expect(focused()).toHaveAttribute('data-iso', '2025-12-10');
    fireEvent.keyDown(grid(), { key: 'Home' });
    expect(focused()).toHaveAttribute('data-iso', '2025-12-07');
    fireEvent.keyDown(grid(), { key: 'End' });
    expect(focused()).toHaveAttribute('data-iso', '2025-12-13');
    fireEvent.click(focused());
    expect(onChange).toHaveBeenCalledWith('2025-12-13');
  });
});
