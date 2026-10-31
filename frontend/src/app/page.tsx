import type { Metadata } from 'next';
import { RadarExperience } from '@/components/radar/RadarExperience';

export const metadata: Metadata = {
  title: { absolute: "RailVerse 3D — Live Radar of India's railway network" },
  description:
    "Interactive 3D globe of India's railway network: stations, connections and tracked journeys, with every position labelled as reported, estimated or timetable-based.",
  alternates: { canonical: '/' },
};

export default function RadarPage() {
  return <RadarExperience />;
}
