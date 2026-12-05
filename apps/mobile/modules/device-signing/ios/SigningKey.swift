import CryptoKit
import Foundation
import LocalAuthentication
import Security

/**
 Podpisový klíč zařízení (#276, kontrakt `packages/contracts/signatures/device-signature.json`):
 P-256 v Secure Enclave, soukromá část telefon nikdy neopustí. Každé použití chce přítomnost
 uživatele (`.userPresence`): Face ID, nebo kód telefonu. Klíč tak přežije přidání obličeje
 a server nedostane jiný klíč téhož zařízení (`signing_key_exists`).
 */
enum SigningKey {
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
    if SecureEnclave.isAvailable {
      return try keyAttributes(flags: [.privateKeyUsage, .userPresence], extra: [kSecAttrTokenID as String: kSecAttrTokenIDSecureEnclave])
    }
    #if DEBUG
      // DevOnly: simulátor Secure Enclave nemá. Vývojový build tam drží softwarový klíč v klíčence
      // se stejnou ochranou přítomností uživatele; vydaný build bez Secure Enclave klíč nevytvoří.
      return try keyAttributes(flags: [.userPresence], extra: [:])
    #else
      throw SigningFailure.unavailable
    #endif
  }

  private static func keyAttributes(flags: SecAccessControlCreateFlags, extra: [String: Any]) throws -> [String: Any] {
    var error: Unmanaged<CFError>?
    guard let access = SecAccessControlCreateWithFlags(nil, kSecAttrAccessibleWhenPasscodeSetThisDeviceOnly, flags, &error) else {
      throw SigningFailure.from(error)
    }

    return extra.merging([
      kSecAttrKeyType as String: kSecAttrKeyTypeECSECPrimeRandom,
      kSecAttrKeySizeInBits as String: 256,
      kSecPrivateKeyAttrs as String: [
        kSecAttrIsPermanent as String: true,
        kSecAttrApplicationTag as String: tag,
        kSecAttrAccessControl as String: access,
      ] as [String: Any],
    ]) { own, _ in own }
  }
}
