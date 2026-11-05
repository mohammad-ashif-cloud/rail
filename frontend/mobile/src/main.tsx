import '@fontsource-variable/inter';
import '@fontsource-variable/sora';
import '@fontsource-variable/jetbrains-mono';
import 'bootstrap/dist/css/bootstrap.min.css';
import '../../src/app/globals.css';
import './mobile.css';
import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { LocalNotifications } from '@capacitor/local-notifications';
import { MobileApp } from './MobileApp';

// Tapping the destination-alarm notification opens that journey (its url is "/onboard#<pack id>").
void LocalNotifications.addListener('localNotificationActionPerformed', (event) => {
  const url = event.notification.extra?.url;
  if (typeof url === 'string' && url.includes('#')) window.location.hash = url.slice(url.indexOf('#') + 1);
}).catch(() => undefined);

createRoot(document.getElementById('root')!).render(
  <StrictMode>
    <MobileApp />
  </StrictMode>,
);
