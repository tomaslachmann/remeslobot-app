# Lokální Expo modul podpisu zařízení (#276); autolinking ho najde ve složce `modules` aplikace.
Pod::Spec.new do |s|
  s.name           = 'DeviceSigning'
  s.version        = '1.0.0'
  s.summary        = 'Podpisový klíč zařízení v Secure Enclave (P-256, ECDSA se SHA-256).'
  s.homepage       = 'https://github.com/tomaslachmann/remeslobot-app'
  s.license        = { type: 'Proprietary' }
  s.author         = 'Remeslobot'
  s.platforms      = { :ios => '16.4' }
  s.swift_version  = '5.9'
  s.source         = { git: '' }
  s.static_framework = true

  s.dependency 'ExpoModulesCore'

  s.source_files = '**/*.swift'
  s.pod_target_xcconfig = {
    'DEFINES_MODULE' => 'YES',
    'SWIFT_COMPILATION_MODE' => 'wholemodule'
  }
end
