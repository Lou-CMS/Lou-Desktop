; What Lou Desktop's Windows installer does differently from Tauri's own (tauri.conf.json, bundle.windows.nsis).
; The texts are in English.nsh.

!define MUI_CUSTOMFUNCTION_GUIINIT PreselectUpdate

; Tauri's page gives the focus to its first choice, and Windows checks a radio button that gets the focus: without
; this, "Uninstall" would be checked again. Only for that page: NSIS_HOOK_PREFINISHPAGE below puts the original back.
!undef NSD_SetFocus
!define NSD_SetFocus "!insertmacro FocusCheckedChoice "
!macro FocusCheckedChoice FIRST
  ${If} $ReinstallPageCheck = 2
    System::Call "user32::SetFocus(p$ReinstallSecondOption)"
  ${Else}
    System::Call "user32::SetFocus(p${FIRST})"
  ${EndIf}
!macroend

; Over an older version, "Update" is the preselected choice (Tauri preselects uninstalling first, which takes the
; shortcuts along and offers to delete the app's data). Not over the same version: there the second choice uninstalls.
; This macro only serves as the place for the function: it comes after the page's variables.
!macro NSIS_HOOK_PREFINISHPAGE
  !undef NSD_SetFocus
  !define NSD_SetFocus "!insertmacro __NSD_SetFocus "
  Function PreselectUpdate
    ReadRegStr $ExistingVersion SHCTX "${UNINSTKEY}" "DisplayVersion"
    ${If} $ExistingVersion != ""
      nsis_tauri_utils::SemverCompare "${VERSION}" $ExistingVersion
      Pop $VersionCompareResult
      ${If} $VersionCompareResult = 1
        StrCpy $ReinstallPageCheck 2
      ${EndIf}
    ${EndIf}
  FunctionEnd
!macroend

; An update writes over the old files. The ones a new version no longer has would stay, so the program's own two
; folders go first. Sites, settings and unsaved work are in the app data folder, not here.
!macro NSIS_HOOK_PREINSTALL
  !insertmacro CheckIfAppIsRunning "$INSTDIR\${MAINBINARYNAME}.exe" "${PRODUCTNAME}"
  ${If} ${FileExists} "$INSTDIR\${MAINBINARYNAME}.exe"
  ${AndIf} ${FileExists} "$INSTDIR\php-scripts\desktop.php"
    RMDir /r "$INSTDIR\php-scripts"
    RMDir /r "$INSTDIR\lou"
  ${EndIf}
!macroend
