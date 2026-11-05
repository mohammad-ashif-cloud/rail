import { beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';

const post = vi.fn();
vi.mock('axios', async (original) => {
  const actual = await original<typeof import('axios')>();
  return { default: { ...actual.default, post: (...args: unknown[]) => post(...args) } };
});

const { AuthForm } = await import('./AuthForm');

/** The tab and the submit button are both labelled "Create account"; the submit button comes last. */
const submitButton = () => screen.getAllByRole('button', { name: 'Create account' }).at(-1)!;

function fillRegistration() {
  fireEvent.click(screen.getByRole('tab', { name: 'Create account' }));
  fireEvent.change(screen.getByLabelText('Name'), { target: { value: 'Test User' } });
  fireEvent.change(screen.getByLabelText('Email'), { target: { value: 'test@example.test' } });
  fireEvent.change(screen.getByLabelText('Password'), { target: { value: 'correct-horse-42' } });
}

describe('AuthForm registration', () => {
  beforeEach(() => {
    post.mockReset();
  });

  it('asks new users to confirm they are 18 or older and sends the answer', async () => {
    post.mockResolvedValue({ data: { data: { user: { id: 1, name: 'Test User', email: 'test@example.test' } } } });
    const onAuthenticated = vi.fn();
    render(<AuthForm onAuthenticated={onAuthenticated} />);
    expect(screen.queryByLabelText('I am 18 or older')).not.toBeInTheDocument();

    fillRegistration();
    fireEvent.click(screen.getByLabelText('I am 18 or older'));
    fireEvent.click(submitButton());
    await waitFor(() => expect(onAuthenticated).toHaveBeenCalled());
    expect(post).toHaveBeenCalledWith('/api/session/register', expect.objectContaining({ adult: 'on' }));
  });

  it('shows the server refusal next to the checkbox', async () => {
    const refusal = Object.assign(new Error('422'), {
      isAxiosError: true,
      response: { status: 422, data: { error: { message: 'Invalid.', details: { adult: ['You must be 18 or older to create an account.'] } } } },
    });
    post.mockRejectedValue(refusal);
    render(<AuthForm onAuthenticated={vi.fn()} />);
    fillRegistration();
    fireEvent.click(submitButton());
    expect(await screen.findByText('You must be 18 or older to create an account.')).toBeInTheDocument();
    expect(post.mock.calls[0][1]).not.toHaveProperty('adult');
  });
});
