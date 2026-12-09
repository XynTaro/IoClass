#include <SPI.h>
#include <MFRC522.h>
#include <Wire.h>
#include <LiquidCrystal_I2C.h>
#include <WiFi.h>
#include <ETH.h>
#include <NetworkClient.h>
#include <NetworkClientSecure.h>
#include <HTTPClient.h>
#include <ArduinoJson.h>
#include "soc/soc.h"
#include "soc/rtc_cntl_reg.h"

#if !defined(ESP_ARDUINO_VERSION) || ESP_ARDUINO_VERSION < ESP_ARDUINO_VERSION_VAL(3, 0, 0)
#error "W5500 Ethernet failover requires ESP32 Arduino Core 3.0.0 or newer (Boards Manager -> esp32 by Espressif)."
#endif

// =========================================================================
// 1. NETWORK & API CONFIGURATION
// =========================================================================
// Copy esp32/config.h.example to esp32/config.h to override Wi-Fi, LAN & token settings
#if __has_include("config.h")
#include "config.h"
#endif

// IMPORTANT: ESP32 only supports 2.4 GHz Wi-Fi!
// - If using phone hotspot (iPhone): Turn ON "Maximize Compatibility".
// - If using Android hotspot: Set AP Band to "2.4 GHz Band".
#ifndef WIFI_SSID
#define WIFI_SSID "IoClass"
#endif

#ifndef WIFI_PASS
#define WIFI_PASS "11111111"
#endif

#ifndef CLOUD_SCAN_URL
#ifdef SCAN_URL
#define CLOUD_SCAN_URL SCAN_URL
#elif defined(SERVER_BASE)
#define CLOUD_SCAN_URL SERVER_BASE "/scan"
#else
#define CLOUD_SCAN_URL "https://ioclass-production-1n8wom.laravel.cloud/api/rfid/scan"
#endif
#endif

#ifndef LAN_SCAN_URL
#define LAN_SCAN_URL "http://192.168.50.1:8000/api/rfid/scan"
#endif

// Set to true only when plugging the RJ45 cable into a router/switch with DHCP.
// Keep false when plugging the RJ45 cable directly into your laptop (Static IP).
#ifndef ETH_USE_DHCP
#define ETH_USE_DHCP false
#endif

#ifndef DEVICE_TOKEN
#define DEVICE_TOKEN "esp32-room-b"
#endif

const unsigned long CLOUD_TIMEOUT_MS    = 15000; // 15s timeout for cloud HTTPS roundtrip
const unsigned long LAN_TIMEOUT_MS      = 8000;  // 8s timeout for local RJ45 HTTP roundtrip
const unsigned long SCAN_COOLDOWN       = 2500;  // ms between scans to prevent duplicate taps
const unsigned long WIFI_RETRY_INTERVAL = 30000; // ms between background Wi-Fi reconnect attempts

// Direct RJ45 Static IP configuration (matches laptop Ethernet 192.168.50.1)
IPAddress ethLocalIP(192, 168, 50, 2);
IPAddress ethGateway(192, 168, 50, 1);
IPAddress ethSubnet(255, 255, 255, 0);

// =========================================================================
// 2. PIN DEFINITIONS
// =========================================================================
// RFID RC522 (VSPI)
#define RFID_SS_PIN   5
#define RFID_RST_PIN  16   // Note: If using ESP32-WROVER (PSRAM enabled), change to pin 27 or 4
#define RFID_SCK_PIN  18
#define RFID_MISO_PIN 19
#define RFID_MOSI_PIN 23

// W5500 Ethernet Module (HSPI — separate SPI bus from RC522)
#define ETH_SPI_SCK   14
#define ETH_SPI_MISO  26   // Avoid GPIO 12 (ESP32 boot strapping pin)
#define ETH_SPI_MOSI  13
#define ETH_CS_PIN    15
#define ETH_INT_PIN   27
#define ETH_RST_PIN   33

// I2C LCD 1602 (Default address 0x27 or 0x3F)
#define I2C_SDA_PIN   21
#define I2C_SCL_PIN   22

// Buzzer (Passive or Active)
#define BUZZER_PIN    4

// =========================================================================
// 3. HARDWARE & NETWORK INSTANCES
// =========================================================================
MFRC522 rfid(RFID_SS_PIN, RFID_RST_PIN);
LiquidCrystal_I2C lcd(0x27, 16, 2); // Change 0x27 to 0x3F if your LCD shows solid white boxes
SPIClass ethSPI(HSPI);

volatile bool wifiReady = false;
volatile bool ethReady  = false;
unsigned long lastScan  = 0;
unsigned long lastWifiRetry = 0;

enum TransportState {
  TRANSPORT_NONE,
  TRANSPORT_WIFI,
  TRANSPORT_LAN
};

TransportState lastShownTransport = TRANSPORT_NONE;
bool hasShownInitialTransport     = false;

// =========================================================================
// 4. LCD & AUDIO HELPERS
// =========================================================================
void showLCD(const char* line1, const char* line2 = "") {
  lcd.clear();
  lcd.setCursor(0, 0);
  lcd.print(line1);
  lcd.setCursor(0, 1);
  lcd.print(line2);
}

String lcdTruncate(String str, int maxLen = 16) {
  if (str.length() > maxLen) {
    return str.substring(0, maxLen);
  }
  return str;
}

TransportState activeTransport() {
  if (wifiReady && WiFi.status() == WL_CONNECTED) {
    return TRANSPORT_WIFI;
  }
  if (ethReady && ETH.linkUp()) {
    return TRANSPORT_LAN;
  }
  return TRANSPORT_NONE;
}

void showIdleLCD() {
  TransportState state = activeTransport();
  lastShownTransport = state;
  hasShownInitialTransport = true;

  if (state == TRANSPORT_WIFI) {
    showLCD("Ready [WiFi]", "Tap your card");
  } else if (state == TRANSPORT_LAN) {
    showLCD("Ready [LAN]", "Tap your card");
  } else {
    showLCD("No Connection", "Check WiFi/LAN");
  }
}

// Stop PWM cleanly so buzzer never gets stuck on in ESP32 Core 3.x
void stopBuzzer() {
  ledcWriteTone(BUZZER_PIN, 0);
  ledcWrite(BUZZER_PIN, 0);
}

void playTone(int freq, int durationMs) {
  ledcWriteTone(BUZZER_PIN, freq);
  delay(durationMs);
  stopBuzzer();
}

// Tap In / Session Success: Rising pitch
void beepSuccess() {
  playTone(2800, 100);
  delay(30);
  playTone(3500, 120);
}

// Tap Out / Goodbye: Falling pitch
void beepTapOut() {
  playTone(3500, 100);
  delay(30);
  playTone(2800, 120);
}

// Notice / Cooldown: Single neutral tone
void beepNotice() {
  playTone(2000, 90);
}

// Error tone: Double low buzz
void beepError() {
  playTone(600, 220);
  delay(80);
  playTone(600, 220);
}

// =========================================================================
// 5. NETWORK EVENT HANDLER & WI-FI / ETHERNET INITIALIZATION
// =========================================================================
void onNetworkEvent(arduino_event_id_t event) {
  switch (event) {
    case ARDUINO_EVENT_WIFI_STA_GOT_IP:
      wifiReady = true;
      WiFi.setDefault();
      Serial.print("[WiFi] Connected! IP: ");
      Serial.println(WiFi.localIP());
      break;

    case ARDUINO_EVENT_WIFI_STA_DISCONNECTED:
      wifiReady = false;
      if (ethReady && ETH.linkUp()) {
        ETH.setDefault();
        Serial.println("[Failover] Wi-Fi lost -> Switched default route to Ethernet LAN.");
      } else {
        Serial.println("[WiFi] Disconnected.");
      }
      break;

    case ARDUINO_EVENT_ETH_START:
      Serial.println("[ETH] W5500 Ethernet started.");
      ETH.setHostname("ioclass-rfid");
      break;

    case ARDUINO_EVENT_ETH_CONNECTED:
      Serial.println("[ETH] RJ45 link UP.");
      if (!ETH_USE_DHCP) {
        ethReady = true;
        if (!wifiReady) {
          ETH.setDefault();
        }
      }
      break;

    case ARDUINO_EVENT_ETH_GOT_IP:
      ethReady = true;
      Serial.print("[ETH] Ready! IP: ");
      Serial.println(ETH.localIP());
      if (!wifiReady) {
        ETH.setDefault();
      }
      break;

    case ARDUINO_EVENT_ETH_LOST_IP:
    case ARDUINO_EVENT_ETH_DISCONNECTED:
    case ARDUINO_EVENT_ETH_STOP:
      ethReady = false;
      Serial.println("[ETH] RJ45 link DOWN.");
      if (wifiReady && WiFi.status() == WL_CONNECTED) {
        WiFi.setDefault();
      }
      break;

    default:
      break;
  }
}

void initEthernet() {
  Serial.println("[ETH] Initializing W5500 on HSPI (SCK=14, MISO=26, MOSI=13, CS=15, INT=27, RST=33)...");
  ethSPI.begin(ETH_SPI_SCK, ETH_SPI_MISO, ETH_SPI_MOSI, ETH_CS_PIN);

  if (!ETH.begin(ETH_PHY_W5500, 1, ETH_CS_PIN, ETH_INT_PIN, ETH_RST_PIN, ethSPI)) {
    Serial.println("[ETH] W5500 not detected! Check HSPI wiring and 3.3V power.");
    return;
  }

  if (!ETH_USE_DHCP) {
    ETH.config(ethLocalIP, ethGateway, ethSubnet);
    Serial.printf("[ETH] Static IP configured: %s -> Laptop: %s\n",
                  ethLocalIP.toString().c_str(),
                  ethGateway.toString().c_str());

    if (ETH.linkUp()) {
      ethReady = true;
      if (!wifiReady) {
        ETH.setDefault();
      }
    }
  }
}

void connectWiFi() {
  if (WiFi.status() == WL_CONNECTED) {
    wifiReady = true;
    WiFi.setDefault();
    return;
  }

  wifiReady = false;
  showLCD("Connecting WiFi", lcdTruncate(String(WIFI_SSID)).c_str());
  Serial.printf("\n[WiFi] Attempting connection to SSID: \"%s\" ...\n", WIFI_SSID);

  WiFi.mode(WIFI_STA);
  WiFi.begin(WIFI_SSID, WIFI_PASS);

  unsigned long start = millis();
  while (WiFi.status() != WL_CONNECTED && (millis() - start < 10000)) {
    delay(400);
    yield();
    Serial.print(".");
  }
  Serial.println();

  if (WiFi.status() == WL_CONNECTED) {
    wifiReady = true;
    WiFi.setDefault();
    Serial.print("[WiFi] Connected successfully! IP: ");
    Serial.println(WiFi.localIP());
    showLCD("WiFi Connected", WiFi.localIP().toString().c_str());
    delay(1200);
  } else {
    int st = WiFi.status();
    Serial.printf("[WiFi] Initial connect failed (status %d). Checking LAN backup...\n", st);

    if (ethReady && ETH.linkUp()) {
      ETH.setDefault();
      showLCD("WiFi Unavailable", "Using LAN Backup");
      delay(1200);
    } else {
      showLCD("WiFi Failed", "Check WiFi/LAN");
      beepError();
    }
  }
  lastWifiRetry = millis();
}

// =========================================================================
// 6. RFID UID PARSER
// =========================================================================
String readUID() {
  String uid = "";
  for (byte i = 0; i < rfid.uid.size; i++) {
    if (rfid.uid.uidByte[i] < 0x10) uid += "0";
    uid += String(rfid.uid.uidByte[i], HEX);
  }
  uid.toUpperCase();
  return uid;
}

String buildName(JsonObject data, const char* type) {
  String fname = "";
  String lname = "";

  if (strcmp(type, "student") == 0) {
    fname = data["stu_fname"] | "";
    lname = data["stu_lname"] | "";
  } else {
    fname = data["tch_fname"] | "";
    lname = data["tch_lname"] | "";
  }

  String fullName = fname + " " + lname;
  fullName.trim();
  return fullName.length() == 0 ? "User" : fullName;
}

// =========================================================================
// 7. API COMMUNICATION (WI-FI CLOUD PRIMARY -> RJ45 LAN BACKUP)
// =========================================================================
int postScanToUrl(const char* url, const String& payload, unsigned long timeoutMs, String& responseOut) {
  HTTPClient http;
  NetworkClient plainClient;
  NetworkClientSecure secureClient;

  bool isHttps = strncmp(url, "https://", 8) == 0;
  if (isHttps) {
    secureClient.setInsecure();
    http.begin(secureClient, url);
  } else {
    http.begin(plainClient, url);
  }

  http.setUserAgent("ESP32-IoClass-Reader");
  http.setFollowRedirects(HTTPC_STRICT_FOLLOW_REDIRECTS);
  http.setTimeout(timeoutMs);
  http.addHeader("Content-Type", "application/json");
  http.addHeader("Accept", "application/json");
  http.addHeader("X-Device-Token", DEVICE_TOKEN);

  int httpCode = http.POST(payload);
  Serial.printf("[HTTP] POST %s -> Code %d\n", url, httpCode);

  if (httpCode > 0) {
    responseOut = http.getString();
  } else {
    Serial.printf("[HTTP] Request failed: %s\n", http.errorToString(httpCode).c_str());
  }

  http.end();
  return httpCode;
}

void sendScan(const String& uid) {
  // Build JSON Payload once
#if ARDUINOJSON_VERSION_MAJOR >= 7
  JsonDocument body;
#else
  StaticJsonDocument<128> body;
#endif

  body["rfid_uid"] = uid;
  String payload;
  serializeJson(body, payload);

  int httpCode = -1;
  String response = "";
  bool triedCloud = false;

  // 1. Primary: Wi-Fi -> Laravel Cloud (HTTPS)
  if (WiFi.status() == WL_CONNECTED) {
    triedCloud = true;
    WiFi.setDefault();
    httpCode = postScanToUrl(CLOUD_SCAN_URL, payload, CLOUD_TIMEOUT_MS, response);
  }

  // 2. Failover: RJ45 Ethernet -> Local Laptop Server (HTTP)
  if (httpCode <= 0 && ethReady && ETH.linkUp()) {
    if (triedCloud) {
      Serial.println("[Failover] Cloud unreachable over Wi-Fi -> Retrying via RJ45 LAN...");
      showLCD("WiFi Timeout", "Trying LAN...");
    }
    ETH.setDefault();
    httpCode = postScanToUrl(LAN_SCAN_URL, payload, LAN_TIMEOUT_MS, response);
  }

  // 3. Neither interface succeeded
  if (httpCode <= 0) {
    if (!wifiReady && !(ethReady && ETH.linkUp())) {
      showLCD("No Connection", "Check WiFi/LAN");
    } else {
      showLCD("Server Error", "Cannot connect");
    }
    beepError();
    return;
  }

  if (httpCode == 401) {
    showLCD("Token Rejected", "Check Env Token");
    Serial.println("[HTTP] 401 Unauthorized: DEVICE_TOKEN does not match Laravel .env");
    beepError();
    return;
  }

  if (httpCode == 429) {
    showLCD("Rate Limited", "Wait a moment");
    beepError();
    return;
  }

  if (httpCode != 200) {
    showLCD("Server Error", ("HTTP " + String(httpCode)).c_str());
    beepError();
    return;
  }

  Serial.println("[HTTP Response] " + response);

  // Parse JSON response
#if ARDUINOJSON_VERSION_MAJOR >= 7
  JsonDocument doc;
#else
  StaticJsonDocument<1024> doc;
#endif

  DeserializationError err = deserializeJson(doc, response);
  if (err) {
    showLCD("JSON Error", "Parse failed");
    beepError();
    return;
  }

  bool success = doc["success"] | false;

  // ── CASE 1: UNKNOWN CARD ──────────────────────────────────────────────
  if (!success) {
    showLCD("UNKNOWN CARD", "Add via web UI");
    beepError();
    return;
  }

  const char* action = doc["action"] | "";
  JsonObject  data   = doc["data"];

  // ── CASE 2: TEACHER TAP ───────────────────────────────────────────────
  if (strcmp(action, "session_started") == 0) {
    String name = lcdTruncate(buildName(data, "teacher"));
    JsonObject session = doc["session"];
    const char* subj   = session["subj_name"] | "";

    if (strlen(subj) > 0) {
      showLCD(lcdTruncate(String(subj)).c_str(), name.c_str());
    } else {
      showLCD("SESSION OPEN", name.c_str());
    }
    beepSuccess();
    return;
  }

  if (strcmp(action, "session_ended") == 0) {
    String name = lcdTruncate(buildName(data, "teacher"));
    showLCD("SESSION ENDED", name.c_str());
    beepTapOut();
    return;
  }

  if (strcmp(action, "no_schedule") == 0) {
    String name = lcdTruncate(buildName(data, "teacher"));
    showLCD("NO SCHEDULE", name.c_str());
    beepNotice();
    return;
  }

  if (strcmp(action, "wrong_section") == 0) {
    String name = lcdTruncate(buildName(data, "teacher"));
    showLCD("WRONG SECTION", name.c_str());
    beepError();
    return;
  }

  // ── CASE 3: STUDENT TAP OUT ───────────────────────────────────────────
  if (strcmp(action, "time_out") == 0) {
    String name = lcdTruncate(buildName(data, "student"));
    showLCD("TIME OUT / BYE", name.c_str());
    beepTapOut();
    return;
  }

  // ── CASE 4: STUDENT TAP IN & ATTENDANCE STATES ────────────────────────
  if (strcmp(action, "attendance") == 0) {
    String name = lcdTruncate(buildName(data, "student"));

    JsonObject att        = doc["attendance"];
    const char* attAction = att["action"] | "";
    bool       already    = att["already_checked_in"] | false;
    bool       alreadyOut = att["already_timed_out"] | false;
    bool       noClass    = att["non_school_day"] | false;
    const char* status    = att["status"] | "present";

    String line1;
    if (noClass) {
      line1 = "NO CLASS TODAY";
      beepNotice();
    } else if (alreadyOut) {
      line1 = "ALREADY OUT";
      beepNotice();
    } else if (strcmp(attAction, "cooldown") == 0) {
      line1 = "WAIT TO TAP OUT";
      beepNotice();
    } else if (already) {
      line1 = "ALREADY RECORDED";
      beepNotice();
    } else if (strcmp(status, "late") == 0) {
      line1 = "LATE";
      beepSuccess();
    } else {
      line1 = "PRESENT";
      beepSuccess();
    }

    showLCD(lcdTruncate(line1).c_str(), name.c_str());
    return;
  }
}

// =========================================================================
// 8. SETUP & INITIALIZATION
// =========================================================================
void setup() {
  // Disable brownout detector to prevent reboot loops during network power spikes
  WRITE_PERI_REG(RTC_CNTL_BROWN_OUT_REG, 0);

  Serial.begin(115200);
  delay(100);
  Serial.println("\n\n========================================");
  Serial.println(">> IoClass ESP32 RFID Reader Starting <<");
  Serial.println("========================================");

  // Initialize Buzzer PWM
  ledcAttach(BUZZER_PIN, 2000, 8);
  stopBuzzer();

  // Initialize I2C & LCD
  Wire.begin(I2C_SDA_PIN, I2C_SCL_PIN);
  lcd.init();
  lcd.backlight();
  showLCD("IoClass Reader", "Starting up...");

  // Initialize VSPI & RC522 RFID
  SPI.begin(RFID_SCK_PIN, RFID_MISO_PIN, RFID_MOSI_PIN, RFID_SS_PIN);
  rfid.PCD_Init();

  byte versionReg = rfid.PCD_ReadRegister(rfid.VersionReg);
  if (versionReg == 0x00 || versionReg == 0xFF) {
    Serial.println("[ERROR] RC522 RFID Module NOT responding!");
    Serial.println("  -> Check SPI wiring (SCK=18, MISO=19, MOSI=23, SS=5, RST=16)");
    Serial.println("  -> Check RC522 power (Must be 3.3V, NOT 5V)");
    showLCD("RFID Error", "Check Wiring");
    delay(2000);
  } else {
    Serial.printf("[RFID] RC522 connected! Firmware version: 0x%02X\n", versionReg);
  }

  // Register unified Wi-Fi + Ethernet event listener before bringing up interfaces
  Network.onEvent(onNetworkEvent);

  // Initialize W5500 Ethernet backup first, then connect Wi-Fi primary
  initEthernet();
  connectWiFi();

  showIdleLCD();
  Serial.println(">> IoClass ESP32 Ready (Wi-Fi Primary + W5500 LAN Failover) <<");
}

// =========================================================================
// 9. MAIN LOOP
// =========================================================================
void loop() {
  // Update LCD automatically when transport changes between WiFi <-> LAN <-> Offline
  TransportState currentTransport = activeTransport();
  if (!hasShownInitialTransport || currentTransport != lastShownTransport) {
    showIdleLCD();
  }

  // Background non-blocking Wi-Fi retry if Wi-Fi is down
  if (WiFi.status() != WL_CONNECTED && (millis() - lastWifiRetry >= WIFI_RETRY_INTERVAL)) {
    lastWifiRetry = millis();
    Serial.println("[WiFi] Background reconnect attempt...");
    WiFi.disconnect();
    WiFi.begin(WIFI_SSID, WIFI_PASS);
  }

  // Prevent rapid duplicate scans
  if (millis() - lastScan < SCAN_COOLDOWN) return;

  // Look for new RFID card
  if (!rfid.PICC_IsNewCardPresent()) return;
  if (!rfid.PICC_ReadCardSerial()) return;

  lastScan = millis();
  String uid = readUID();
  Serial.print("\n[Card Detected] UID: ");
  Serial.println(uid);

  showLCD("Scanning...", uid.c_str());

  // Send UID via Wi-Fi (Cloud) or failover to RJ45 LAN (Laptop)
  sendScan(uid);

  rfid.PICC_HaltA();
  rfid.PCD_StopCrypto1();

  // Keep result on screen for 2.5 seconds
  delay(2500);
  lastScan = millis();

  showIdleLCD();
}
