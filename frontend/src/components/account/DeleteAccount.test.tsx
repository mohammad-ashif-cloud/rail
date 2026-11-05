import { beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';

const post = vi.fn();
vi.mock('axios', async (original) => {
  const actual = await original<typeof import('axios')>();
  return { default: { ...actual.default, post: (...args: unknown[]) => post(...args) } };
});
const disablePush = vi.fn(() => Promise.resolve());
vi.mock('@/lib/push', () => ({ disablePush: () => disablePush() }));

const { DeleteAccount } = await import('./DeleteAccount');

function openAndSubmit(password: string) {
  fireEvent.click(screen.getByRole('button', { name: /Delete my account/ }));
  fireEvent.change(screen.getByLabelText(/Enter your password/), { target: { value: password } });
  fireEvent.click(screen.getByRole('button', { name: 'Delete permanently' }));
}

describe('DeleteAccount', () => {
  beforeEach(() => {
    post.mockReset();
    disablePush.mockClear();
  });

  it('deletes after the password is confirmed, then forgets the browser push subscription', async () => {
    post.mockResolvedValue({ status: 204 });
    const onDeleted = vi.fn();
    render(<DeleteAccount onDeleted={onDeleted} />);
    openAndSubmit('test-password-1');
    await waitFor(() => expect(onDeleted).toHaveBeenCalled());
    expect(post).toHaveBeenCalledWith('/api/session/delete-account', { password: 'test-password-1' }, expect.anything());
    expect(disablePush).toHaveBeenCalled();
  });

  it('shows why it was refused and keeps the account', async () => {
    post.mockRejectedValue(
      Object.assign(new Error('422'), {
        isAxiosError: true,
        response: { status: 422, data: { error: { message: 'Invalid.', details: { password: ['The password is incorrect.'] } } } },
      }),
    );
    const onDeleted = vi.fn();
    render(<DeleteAccount onDeleted={onDeleted} />);
    openAndSubmit('wrong-password-1');
    expect(await screen.findByText('The password is incorrect.')).toBeInTheDocument();
    expect(onDeleted).not.toHaveBeenCalled();
    expect(disablePush).not.toHaveBeenCalled();
  });
});
