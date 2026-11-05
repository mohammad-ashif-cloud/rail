import type { LocationType, TrainCategory } from '@/lib/api/types';
import { locationSymbolDataUrl, trainIconDataUrl } from '@/lib/trains/trainIcon';

interface GlyphProps {
  size?: number;
  /** Accessible name; decorative (hidden from screen readers) when omitted. */
  title?: string;
  className?: string;
}

/* Data-URL SVGs generated locally: next/image adds nothing here, so plain <img> is intended. */

/** The same train pictogram the map uses: body = category, badge = position reliability. */
export function TrainGlyph({
  category,
  location,
  selected = false,
  size = 22,
  title,
  className = '',
}: GlyphProps & { category: TrainCategory; location: LocationType | null; selected?: boolean }) {
  return (
    // eslint-disable-next-line @next/next/no-img-element
    <img
      src={trainIconDataUrl(category, location, selected)}
      width={size}
      height={size}
      alt={title ?? ''}
      title={title}
      aria-hidden={title ? undefined : true}
      className={`rv-train-glyph ${className}`}
      draggable={false}
    />
  );
}

export function LocationSymbol({ location, size = 12, title, className = '' }: GlyphProps & { location: LocationType }) {
  return (
    // eslint-disable-next-line @next/next/no-img-element
    <img
      src={locationSymbolDataUrl(location)}
      width={size}
      height={size}
      alt={title ?? ''}
      title={title}
      aria-hidden={title ? undefined : true}
      className={`rv-location-symbol ${className}`}
      draggable={false}
    />
  );
}
