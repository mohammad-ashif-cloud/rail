import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import { Speedometer } from './Speedometer';

describe('Speedometer', () => {
  it("shows the phone's measured speed with a needle", () => {
    const { container } = render(<Speedometer kmh={72.4} />);
    expect(screen.getByRole('figure', { name: "Speed 72 km/h, measured by your phone's GPS" })).toBeInTheDocument();
    expect(screen.getByText('72')).toBeInTheDocument();
    expect(container.querySelector('.rv-speedo-needle')).not.toBeNull();
  });

  it('shows no needle before a speed is measured', () => {
    const { container } = render(<Speedometer kmh={null} />);
    expect(screen.getByRole('figure', { name: 'Speed not measured yet' })).toBeInTheDocument();
    expect(screen.getByText('—')).toBeInTheDocument();
    expect(container.querySelector('.rv-speedo-needle')).toBeNull();
  });
});
