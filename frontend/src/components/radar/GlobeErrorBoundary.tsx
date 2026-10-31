'use client';

import { Component, type ReactNode } from 'react';

/** If WebGL initialisation or rendering fails, show the 2D fallback instead of a blank area. */
export class GlobeErrorBoundary extends Component<{ fallback: ReactNode; children: ReactNode; onError?: () => void }, { failed: boolean }> {
  state = { failed: false };

  static getDerivedStateFromError() {
    return { failed: true };
  }

  componentDidCatch() {
    this.props.onError?.();
  }

  render() {
    return this.state.failed ? this.props.fallback : this.props.children;
  }
}
