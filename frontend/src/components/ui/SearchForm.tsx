import { Search } from 'lucide-react';

/** Plain GET form: works without JavaScript and keeps results shareable by URL. */
export function SearchForm({
  action,
  defaultValue,
  placeholder,
  label,
  children,
}: {
  action: string;
  defaultValue?: string;
  placeholder: string;
  label: string;
  children?: React.ReactNode;
}) {
  return (
    <form action={action} method="get" role="search" className="d-flex flex-column flex-sm-row gap-2" style={{ maxWidth: 720 }}>
      <label htmlFor={`${action}-q`} className="visually-hidden">
        {label}
      </label>
      <input
        id={`${action}-q`}
        name="q"
        type="search"
        className="form-control form-control-lg"
        placeholder={placeholder}
        defaultValue={defaultValue}
        minLength={2}
        maxLength={60}
        required
      />
      {children}
      <button type="submit" className="btn btn-rv btn-lg d-inline-flex align-items-center justify-content-center gap-2">
        <Search size={18} aria-hidden /> Search
      </button>
    </form>
  );
}
