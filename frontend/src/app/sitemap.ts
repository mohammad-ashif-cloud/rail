import type { MetadataRoute } from 'next';
import { siteUrl } from '@/lib/config';

/**
 * Static section pages. Train and station pages are discoverable through internal links;
 * a generated per-entity sitemap can be added once the dataset is refreshed from a licensed source.
 */
export default function sitemap(): MetadataRoute.Sitemap {
  return ['', '/trains', '/stations', '/routes', '/disruptions', '/cell-towers', '/about'].map((path) => ({
    url: `${siteUrl}${path}`,
    changeFrequency: path === '' ? 'daily' : 'weekly',
    priority: path === '' ? 1 : 0.7,
  }));
}
