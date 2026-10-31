@echo off
REM RailVerse helper launcher: runs rv.ps1 without changing the machine execution policy.
powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%~dp0rv.ps1" %*
