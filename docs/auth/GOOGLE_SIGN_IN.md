# Inicio de sesión con Google

El inicio de sesión nativo envía un ID token cuya audiencia (`aud`) debe coincidir con el cliente web de `config/google_oauth.php`. Si Google incluye un presentador (`azp`), debe coincidir con el cliente web o con un cliente nativo registrado en `android_client_ids` o `ios_client_ids`.

El cliente iOS debe coincidir con `CLIENT_ID` de `ios/Runner/GoogleService-Info.plist` y con `GOOGLE_IOS_CLIENT_ID` de `ios/Flutter/Viax.xcconfig`. Al cambiar el cliente, actualiza también la lista del backend. La firma, el emisor y la expiración se verifican en el servidor.
