# Entrega de las fases 1 a 42

Documentación técnica y funcional del **Dashboard Comercial** y de lo que cambió en Reportes. Cerrada el 27 de diciembre de 2026. Se hizo con el código, los cambios guardados en git, las pruebas corridas ese día y la copia local.

| Parte | Qué trae |
|---|---|
| [1. Resumen](1-resumen.md) | Qué se hizo en cada fase, qué es nuevo, qué cambió y qué errores se corrigieron |
| [2. Procesos y lógica](2-procesos-y-logica.md) | Cómo era antes y cómo es ahora, reglas, base de datos, API, permisos y tareas automáticas |
| [3. Dashboard Comercial](3-dashboard-comercial.md) | Cada pantalla, indicador, filtro, botón, formulario y tabla: de dónde sale y cómo se calcula |
| [4. Manual de pruebas](4-manual-de-pruebas.md) | Paso a paso para probar cada módulo |
| [5. Regresión e integración](5-regresion-e-integracion.md) | Que lo anterior siga funcionando: seguridad, velocidad, datos y comunicación |
| [6. Lista de comprobación](6-lista-de-comprobacion.md) | Estado de cada prueba y su prioridad |
| [7. Estado real](7-estado-real.md) | Qué está terminado, qué no se probó, errores conocidos y riesgos |
| [8. Qué debo activar o crear](8-que-activar-o-crear.md) | Plantillas de WhatsApp, módulos, permisos, comandos y claves |
| [9. Mensaje para gerencia](9-mensaje-para-gerencia.md) | Qué se hizo, qué falta y qué hay que decidir |
| [Anexo: archivos](anexo-archivos.md) | Archivos creados, modificados y eliminados |

La misma guía de pruebas está en PDF: [Guia-de-pruebas.pdf](Guia-de-pruebas.pdf). Para gerencia, todo lo implementado y las decisiones: [Informe-para-gerencia.pdf](Informe-para-gerencia.pdf).

Cada módulo tiene además su documento propio en `docs/`. Las reglas para quien programe están en `AGENTS.md`. Si algo de aquí no coincide con el código, manda el código.

**Una prueba dice «Aprobada» solo si se corrió.** Lo demás dice «Pendiente», aunque el módulo esté instalado.
