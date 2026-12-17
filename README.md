# Banca 14 · recode

Reimplementación moderna del portal `banca_page`, compatible con PHP 8.3 a 8.5. Usa el esquema existente de `iohanes_14`, pero elimina el acoplamiento con PHP 5, consultas concatenadas, credenciales embebidas y dependencias copiadas dentro del repositorio.

## Requisitos

- PHP 8.3 o posterior con `pdo_mysql`, `mbstring`, `json`, `curl` y `openssl`.
- MySQL/MariaDB con el esquema actual de Sistema 14.
- Apache con `mod_rewrite`, Nginx equivalente, o el servidor integrado de PHP para desarrollo.

## Inicio local

1. Ajusta `.env`. El archivo local ya contiene la conexión solicitada y está excluido de Git. `APP_URL` vacío detecta automáticamente la carpeta pública; sólo fíjalo cuando exista un proxy inverso.
2. Cambia `APP_KEY` por una cadena aleatoria antes de producción.
3. `SPEI_MODE=local_queue` conserva la operación del portal anterior: registra el retiro con `status=0` para el procesador SPEI compartido. Usa `disabled` para bloquear retiros o `api` sólo con un proveedor documentado.
4. Configura `BANK_LOOKUP_KEY` para identificar tarjetas mediante el servicio original de Sistema 14.
5. `WITHDRAWAL_SOURCE=7` conserva la salida usada explícitamente por el sistema original. Sólo cámbiala después de validar la cuenta y empresa correspondientes.
6. Ejecuta:

   ```powershell
   composer install
   composer test
   php -S 127.0.0.1:8085 -t public
   ```

7. Abre `http://127.0.0.1:8085`.

En Laragon puede abrirse directamente como `http://localhost/banca/recode/`; el punto de entrada de la raíz redirige internamente a `public`. Para producción sigue siendo preferible configurar el `DocumentRoot` directamente en `C:\laragon\www\banca\recode\public`.

### Conciliación de CEP de Umbrella

Configura `STP_RECONCILIATION_URL` y `STP_RECONCILIATION_KEY` en el entorno privado del servidor. Usa un endpoint HTTPS directo. Si el proveedor sólo ofrece HTTP, se puede activar `STP_RECONCILIATION_ALLOW_HTTP=true` para una ruta protegida de confianza. La llave viaja como parámetro por contrato con el proveedor.

Con PHP CLI 8.3 y cURL, ejecuta primero `php bin/reconcile-stp-cep.php --dry-run`. El comando normal consulta la página 0 y envía la fecha vacía, igual que el proceso anterior. Para una consulta explícita acepta `--fecha=20261210` y `--pagina=0`. El resumen JSON conserva los campos anteriores. `total_actualizados` cuenta folios candidatos, aunque un folio no tenga coincidencia local o ya contenga esos valores.

Instala la entrada de [deploy/stp-cep.crontab](deploy/stp-cep.crontab) en el crontab del usuario del servicio, ajustando las rutas absolutas de PHP, aplicación y bitácora. Da a esa cuenta acceso a la configuración y a las tablas necesarias. Al activar el cron, retira únicamente la programación de `actualizaMovimientosUm.php` para que un solo proceso escriba los CEP de Umbrella. El bloqueo MySQL evita solapamientos entre instancias nuevas conectadas al mismo servidor de base de datos. La entrada se ejecuta cada minuto.

El endpoint `GET /health` comprueba la conexión a la base y responde `200` o `503` sin revelar credenciales ni detalles internos.

### Cron web de devoluciones STP

Aplica `database/stp_refunds.sql`, ejecuta `composer install` y configura `STP_REFUND_API_KEY` en el `.env` privado con 64 caracteres hexadecimales aleatorios. Configura también `SECURITY_MAIL_FROM` y el transporte de correo de PHP. Retira la programación de `valida_retiros.php` antes de habilitar el cron web en la misma base. El script anterior no coordina sus abonos con el nuevo proceso.

Programa una petición HTTPS `GET /api/stpRefund.php?api_key=…` desde tu programador. Si guardas la llave en un archivo privado sin salto de línea, puedes usar `curl --fail-with-body --get --data-urlencode 'api_key@/ruta/privada/stp-refund.key' https://banca.sistema14.com/api/stpRefund.php`. Configura el proxy, el servidor y el monitor para que no registren el parámetro `api_key`.

Cada llamada abona como máximo un retiro, empezando por el menor ID que cumpla el criterio original. El cargo fallido queda marcado como procesado y el abono, la captura y la notificación quedan enlazados. El comprobante PDF se envía al correo registrado de la cartera después de confirmar el abono. Si el transporte no acepta el comprobante, se reintenta en llamadas posteriores. Si se detecta un abono del script anterior para un retiro todavía elegible, el registro debe conciliarse antes de continuar.

## Modos SPEI

- `disabled`: bloquea retiros antes de escribir en base de datos. Es el valor seguro inicial.
- `local_queue`: registra retiro, cargo y notificación en las tablas existentes con el estado inicial histórico (`status=0` y datos del proveedor vacíos). El envío depende del procesador SPEI externo que vigila esa base de datos.
- `api`: envía JSON a `SPEI_API_URL` con Bearer token opcional e `Idempotency-Key`. Sólo registra el movimiento cuando el proveedor confirma aceptación.

La variante `api` requiere adaptar el contrato de `src/Service/SpeiGateway.php` al proveedor autorizado. El código anterior no contiene URL ni token de envío SPEI: encolaba en `pre_ejecuta_plantilla`, por eso `SPEI_API_URL` y `SPEI_API_TOKEN` permanecen vacíos en `local_queue`.

### Límites de retiros SPEI

Aplica `database/spei_individual_withdrawal_limits.sql` en la base compartida si todavía no existe la tabla. El sistema admite hasta $50,000 MXN por retiro SPEI, tanto en el formulario individual como en cada fila de una plantilla. El tope de $80,000 MXN al día por tarjeta o CLABE suma los envíos de ambos flujos y de todas las carteras. El día se determina al autorizar con la hora de Ciudad de México. El total de la plantilla puede superar $80,000 MXN si los destinos respetan sus topes y hay saldo suficiente. Los traspasos internos conservan sus reglas actuales.

La vista previa comprueba el monto de cada fila y la suma del archivo por destino. Al autorizar se comprueba también el acumulado del día y se guarda la plantilla completa en una transacción. La misma tabla conserva los retiros individuales ya registrados. Las plantillas autorizadas antes de este cambio no tienen reserva de cupo. Si una respuesta SPEI directa queda sin confirmar, su folio conserva el cupo de ese día para evitar que un reintento con otra referencia rebase el límite.

## Seguridad y compatibilidad

- El inicio de sesión valida los hashes modernos y heredados y conserva el valor de `usuarios.password`.
- TOTP es compatible con las claves Base32 guardadas en `usuarios.2fa`.
- Todos los POST requieren CSRF y todas las consultas variables son preparadas.
- Los traspasos bloquean las filas relevantes y crean cargo/abono dentro de una transacción.
- Los traspasos requieren una cartera de origen activa, líder y asignada a un grupo. El destino debe estar activo y pertenecer al mismo grupo o estar autorizado para ese origen en `transfer_exceptions`. Aplica `database/transfer_exceptions.sql` antes de desplegar. La migración registra la excepción 117 → 176. La autorización se vuelve a comprobar dentro de la transacción.
- En retiros, sólo se conserva un concepto compuesto completamente por números (máximo 50 dígitos); cualquier otro valor se registra como `Deposito`.
- WebAuthn/Passkeys funciona como acceso adicional a contraseña y TOTP. Dev2 y Banca usan el RP ID compartido `sistema14.com` y reutilizan `usuarios_passkeys` sin copiar claves privadas. Cada despliegue valida exclusivamente su propio origen.
- La administración de Passkeys está disponible en Seguridad: registro, listado, cambio de nombre y eliminación con CSRF, propiedad y autenticación reciente.
- El retiro por plantilla usa el archivo XLS original, carga automáticamente su vista previa y admite hasta 100 retiros. Las tarjetas de 16 dígitos se identifican enviando únicamente su BIN de seis dígitos a `old.sistema14.com`; las CLABE se resuelven con el catálogo local.
- Con un proveedor externo, las operaciones confirmadas antes de un fallo no pueden revertirse; el proveedor debe soportar idempotencia y conciliación.

Consulta [docs/ANALISIS_LEGACY.md](docs/ANALISIS_LEGACY.md) para el mapa funcional y las decisiones de migración.
El diseño transaccional de las tres tablas de retiros se documenta en [docs/REGISTRO_MOVIMIENTOS.md](docs/REGISTRO_MOVIMIENTOS.md).

## Endpoints WebAuthn

Todos son `POST`, devuelven JSON sin caché y se atienden mediante `?webauthn=`:

- `login-options` y `login-verify`: públicos, con límite por IP e identidad.
- `register-options` y `register-verify`: requieren sesión y CSRF.
- `rename`: requiere sesión, CSRF y propiedad de la credencial.
- `delete`: además exige autenticación reciente y conservar un método alternativo de acceso.

Usa estos valores en el `.env` privado del despliegue correspondiente. La cookie queda limitada a su host.

| Entorno | `APP_URL` y `WEBAUTHN_ORIGIN` | `SESSION_NAME` |
| --- | --- | --- |
| Dev2 | `https://dev2.sistema14.com` | `S14DEV2SESSION` |
| Banca | `https://banca.sistema14.com` | `S14BANCASESSION` |

En ambos despliegues usa `WEBAUTHN_ENABLED=true`, `WEBAUTHN_RP_ID=sistema14.com`, `SESSION_COOKIE_DOMAIN=`, cookies Secure y HttpOnly, y SameSite=Lax. Conserva el valor compartido de `WEBAUTHN_HANDLE_SECRET` en la configuración privada y la tabla `usuarios_passkeys` existente. El primer acceso en Banca genera una sesión nueva. El archivo `.env` está excluido de Git.

Los índices recomendados están en `database/recommended_indexes.sql`. Deben aplicarse en una ventana de mantenimiento después de medirlos con `EXPLAIN`; la instalación no modifica automáticamente tablas de producción.

## Activación obligatoria de 2FA

Una cuenta sin 2FA puede iniciar sesión en el portal para configurarlo. La pantalla presenta un QR privado que vence en cinco minutos y confirma la activación con el código de la aplicación y la contraseña de la cuenta. La API móvil indica que debe configurarse desde el portal antes de entregar o renovar un token.

Después de guardar el 2FA, el portal envía una notificación a la dirección registrada en `usuarios.email` mediante el transporte de correo de PHP. Configura `SECURITY_MAIL_FROM` con un remitente válido del servidor y verifica el transporte al desplegar. Si el envío no es aceptado, la pantalla de Seguridad avisa al usuario y la activación se conserva.

## Compatibilidad con el formulario histórico de traspasos

`POST /api/reboteTraspaso.php` acepta los campos del formulario histórico y responde con un arreglo JSON que contiene `estatus`, `mensaje` y `subMensaje`. La app puede autenticarse con su `tokenApp` registrado, enviado en el campo `tokenApp` o `token`, o en `Authorization: Bearer`. La cartera de origen se valida contra la cuenta del token. Las sesiones web requieren 2FA y una solicitud acreditada por Fetch Metadata del mismo origen o por el campo `_csrf` o encabezado `X-CSRF-Token`. Aplica `database/legacy_transfer_requests.sql` antes de habilitar el endpoint para que los reintentos con `clave_unica` no dupliquen el traspaso.

## Compatibilidad con la app móvil

- `POST /api/bancaCarterasApi.php` atiende el formulario existente de la app con `token`, `accion`, `carteraDestino`, `monto` y `detalle`. También acepta `clienteOrigen` para `traspasoAbsoluto`, que sólo puede corresponder a la cartera del token. Devuelve los destinos autorizados, incluidas las excepciones registradas. Para usarlo con la app instalada, la URL pública que ya llama la app debe servirse desde este controlador conservando el dominio, la ruta y el cuerpo de la petición. Un reenvío que ya eliminó el token no puede autenticar el traspaso.
- Aplica `database/mobile_transfer_replays.sql` antes de habilitar esta ruta. Cuando la app no manda `clave_unica`, dos solicitudes idénticas del mismo usuario y cartera en 60 segundos se tratan como un mismo traspaso. Si la app envía una clave, se usa el registro de `legacy_transfer_requests.sql`.
- `POST /api/adminLoginApp.php` recibe `usuario`, `password`, `2fa` y `deviceToken` opcional. Conserva los campos y mensajes de acceso y registra el token de notificaciones. Las cuentas con 2FA requieren un código válido. El campo antiguo `tokenFace` no sustituye ese control.
- `POST /api/loginToken.php` recibe `token` y renueva `tokenApp` hasta dos meses calendario después de su emisión si la cuenta y su cartera siguen activas y la emisión está registrada. Si el mes de vencimiento no tiene el día de emisión, el token vence al final de ese mes. Conserva la respuesta de éxito y el prefijo de token vencido.
- `GET /api/dameBancoCatalogoL.php?numero={BIN}` devuelve el cuerpo original del proveedor, incluido `0` cuando no hay coincidencias. Sólo consulta prefijos numéricos de 6 a 8 dígitos.

Antes de activar los accesos móviles, aplica `database/mobile_token_registry.sql` y configura `MOBILE_LEGACY_TOKEN_KEY` en el `.env` privado con el valor exacto que usa `banca_page/api/encriptadorPlus.php`. El formato anterior se conserva para `token` (ID de usuario) y `tokenApp` (`idUsuario,idCliente,AAAA-MM-DD`). El registro guarda sólo la huella y fecha de emisión de `tokenApp`. La huella se vincula al 2FA vigente. Los tokens emitidos antes del cambio o antes de un cambio de 2FA requieren iniciar sesión de nuevo. Los servicios heredados que acepten `tokenApp` por su cuenta deben consultar también el registro antes de autorizar operaciones.

Aplica la migración en la base indicada por `DB_DATABASE` en el servidor. La cuenta de la aplicación necesita permisos `SELECT` e `INSERT` sobre `mobile_token_registry`. Una respuesta correcta de `/health` comprueba la conexión con MySQL. El registro de tokens se usa al emitir o renovar un `tokenApp` válido. Si la API devuelve HTTP 503, revisa la entrada `Banca 14 API móvil` del registro de errores de PHP. `MySQL=1146` indica una tabla inexistente y `MySQL=1142` indica un permiso denegado sobre una tabla.

