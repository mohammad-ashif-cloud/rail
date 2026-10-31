import Link from 'next/link';

export function Pagination({ basePath, params, page, lastPage }: { basePath: string; params: Record<string, string>; page: number; lastPage: number }) {
  if (lastPage <= 1) return null;
  const href = (p: number) => `${basePath}?${new URLSearchParams({ ...params, page: String(p) }).toString()}`;
  return (
    <nav aria-label="Pagination" className="d-flex justify-content-between align-items-center mt-3 small">
      {page > 1 ? (
        <Link className="btn btn-sm btn-rv-ghost" href={href(page - 1)} rel="prev">
          Previous
        </Link>
      ) : (
        <span />
      )}
      <span className="text-muted-rv">
        Page {page} of {lastPage}
      </span>
      {page < lastPage ? (
        <Link className="btn btn-sm btn-rv-ghost" href={href(page + 1)} rel="next">
          Next
        </Link>
      ) : (
        <span />
      )}
    </nav>
  );
}
