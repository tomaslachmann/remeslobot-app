import Foundation
import LocalAuthentication
import Security

/**
 Podpisový klíč zařízení (#276, kontrakt `packages/contracts/signatures/device-signature.json`):
 P-256 v Secure Enclave, soukromá část telefon nikdy neopustí. Každé použití chce ověření uživatele
 podle {@link presence}.
 */
enum SigningKey {
  /**
   Jaké ověření chce každý podpis: `.userPresence`, Face ID nebo kód telefonu (rozhodnutí zakladatele
   5. 12. 2026, ADR 0033). Klíč přežije změnu obličeje a server nedostane jiný klíč téhož zařízení
   (`signing_key_exists`). Kdyby mělo stačit jen Face ID, je to `.biometryCurrentSet` jen tady.
   */
  private static let presence: SecAccessControlCreateFlags = .userPresence

  private static let tag = Data("cz.remeslobot.device-signing".utf8)

  /** `spki_prefix` z vektoru: hlavička SubjectPublicKeyInfo P-256 před bodem X9.63 (dohromady 91 bajtů). */
  private static let spkiPrefix = Data(base64Encoded: "MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgA=")!

  /** Veřejný klíč jako base64 SubjectPublicKeyInfo (DER); klíč vznikne při prvním dotazu. */
  static func publicKeySpki() throws -> String {
    let key = try existing(context: nil) ?? create()
    guard let publicKey = SecKeyCopyPublicKey(key) else { throw SigningFailure.failed("Veřejný klíč nejde přečíst.") }
    var error: Unmanaged<CFError>?
    guard let point = SecKeyCopyExternalRepresentation(publicKey, &error) as Data? else { throw SigningFailure.from(error) }

    return (spkiPrefix + point).base64EncodedString()
  }

  /** Podpis bajtů UTF-8 zprávy (base64 DER, X9.62). Systém se zeptá na obličej nebo kód s důvodem `reason`. */
  static func sign(_ message: String, reason: String) throws -> String {
    let context = LAContext()
    context.localizedReason = reason
    guard let key = try existing(context: context) else { throw SigningFailure.missing }
    #if targetEnvironment(simulator)
      #if DEBUG
        try DevOnlyPresence.confirm(context)
      #else
        // Vydaný build na simulátoru nepodepíše ani vývojovým klíčem, který tam zbyl.
        throw SigningFailure.unavailable
      #endif
    #endif
    var error: Unmanaged<CFError>?
    guard let signature = SecKeyCreateSignature(key, .ecdsaSignatureMessageX962SHA256, Data(message.utf8) as CFData, &error) as Data? else {
      throw SigningFailure.from(error)
    }

    return signature.base64EncodedString()
  }

  private static func existing(context: LAContext?) throws -> SecKey? {
    var query: [String: Any] = [
      kSecClass as String: kSecClassKey,
      kSecAttrApplicationTag as String: tag,
      kSecAttrKeyType as String: kSecAttrKeyTypeECSECPrimeRandom,
      kSecReturnRef as String: true,
    ]
    if let context { query[kSecUseAuthenticationContext as String] = context }
    var item: CFTypeRef?
    let status = SecItemCopyMatching(query as CFDictionary, &item)
    if status == errSecItemNotFound { return nil }
    guard status == errSecSuccess, let item else { throw SigningFailure.failed("Klíč nejde načíst (\(status)).") }

    return (item as! SecKey)
  }

  private static func create() throws -> SecKey {
    var error: Unmanaged<CFError>?
    guard let key = SecKeyCreateRandomKey(try attributes() as CFDictionary, &error) else { throw SigningFailure.from(error) }

    return key
  }

  private static func attributes() throws -> [String: Any] {
    #if targetEnvironment(simulator)
      #if DEBUG
        // DevOnly: simulátor klíč v Secure Enclave ani klíč s ochranou přístupu neumí („not supported
        // on iOS Simulator“). Vývojový build tam drží obyčejný softwarový klíč v klíčence a přítomnost
        // uživatele ověří před podpisem sám ({@see DevOnlyPresence}).
        return keyAttributes(private: [kSecAttrAccessible as String: kSecAttrAccessibleWhenUnlockedThisDeviceOnly], extra: [:])
      #else
        throw SigningFailure.unavailable
      #endif
    #else
      var error: Unmanaged<CFError>?
      guard let access = SecAccessControlCreateWithFlags(nil, kSecAttrAccessibleWhenPasscodeSetThisDeviceOnly, [.privateKeyUsage, presence], &error) else {
        throw SigningFailure.from(error)
      }

      return keyAttributes(private: [kSecAttrAccessControl as String: access], extra: [kSecAttrTokenID as String: kSecAttrTokenIDSecureEnclave])
    #endif
  }

  private static func keyAttributes(private own: [String: Any], extra: [String: Any]) -> [String: Any] {
    extra.merging([
      kSecAttrKeyType as String: kSecAttrKeyTypeECSECPrimeRandom,
      kSecAttrKeySizeInBits as String: 256,
      kSecPrivateKeyAttrs as String: own.merging([kSecAttrIsPermanent as String: true, kSecAttrApplicationTag as String: tag]) { mine, _ in mine },
    ]) { mine, _ in mine }
  }
}

#if DEBUG && targetEnvironment(simulator)
  /** DevOnly: dotaz na obličej nebo kód před podpisem softwarovým klíčem simulátoru; Secure Enclave se ptá sám. */
  enum DevOnlyPresence {
    static func confirm(_ context: LAContext) throws {
      let done = DispatchSemaphore(value: 0)
      var outcome: (ok: Bool, error: Error?) = (false, nil)
      context.evaluatePolicy(.deviceOwnerAuthentication, localizedReason: context.localizedReason) { ok, error in
        outcome = (ok, error)
        done.signal()
      }
      done.wait()
      if outcome.ok { return }
      throw outcome.error.map { SigningFailure.from($0) } ?? SigningFailure.cancelled
    }
  }
#endif
