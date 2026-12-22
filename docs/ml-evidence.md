# Evidencia de Machine Learning (datos sintéticos)

**Todos los datos son sintéticos**, producidos por el generador de `ml_service/train_models.py`. Las métricas miden cuánto recupera cada modelo de ese generador; no miden desempeño clínico ni comportamiento real del inventario.

## Cómo ejecutarlo

Desde la raíz del repositorio, con las dependencias de `ml_service/requirements.txt` ya instaladas:

```sh
python ml_service/evidence_report.py <directorio_de_salida>
python -m pytest ml_service/test_evidence_report.py
```

El primer comando escribe `evidence.json` y `evidence.md`. Entrena en memoria con el mismo generador, partición y semilla (42) del entrenamiento; no lee ni modifica `ml_service/models`. Dos ejecuciones en el mismo entorno producen archivos idénticos.

Entorno de la corrida copiada abajo: Python 3.13.4, scikit-learn 1.9.0, numpy 2.5.1, pandas 3.0.5, joblib 1.5.3.

## Aprendizaje supervisado: inasistencia (No-Show)

2000 muestras: 1600 de entrenamiento y 400 de prueba, con 39,25 % de positivos.

| Modelo | Accuracy | Precision | Recall | F1 | ROC-AUC | VN | FP | FN | VP |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Random Forest | 0.69 | 0.6012 | 0.6242 | 0.6125 | 0.7389 | 178 | 65 | 59 | 98 |
| Clase mayoritaria | 0.6075 | 0.0 | 0.0 | 0.0 | 0.5 | 243 | 0 | 157 | 0 |
| Regresión logística | 0.685 | 0.5896 | 0.6497 | 0.6182 | 0.7453 | 172 | 71 | 55 | 102 |

Validación cruzada estratificada de 5 particiones sobre las 2000 muestras (media ± desviación), con el escalador dentro del pipeline:

| Modelo | Accuracy | Precision | Recall | F1 | ROC-AUC |
| --- | --- | --- | --- | --- | --- |
| Random Forest | 0.703 ± 0.017 | 0.6122 ± 0.0201 | 0.659 ± 0.0251 | 0.6347 ± 0.0208 | 0.7434 ± 0.0188 |
| Clase mayoritaria | 0.6085 ± 0.0012 | 0.0 ± 0.0 | 0.0 ± 0.0 | 0.0 ± 0.0 | 0.5 ± 0.0 |
| Regresión logística | 0.701 ± 0.0103 | 0.6033 ± 0.0116 | 0.6909 ± 0.0364 | 0.6437 ± 0.018 | 0.7583 ± 0.0122 |

Importancia de variables del Random Forest (por impureza):

| Variable | Importancia |
| --- | --- |
| dias_anticipacion | 0.3032 |
| cancelaciones_previas | 0.2869 |
| edad | 0.1474 |
| hora_cita | 0.0775 |
| dia_semana | 0.0651 |
| duracion_minutos | 0.0534 |
| tipo_tratamiento_riesgo | 0.0523 |
| banda_horaria | 0.0141 |

### Interpretación

- **La regresión logística iguala o supera al Random Forest** en recall, F1 y ROC-AUC en la partición de prueba, y también en ROC-AUC en la validación cruzada. El bosque solo queda arriba en accuracy y precision, por poco. Es esperable: el generador calcula la probabilidad con una función logística lineal, justo la forma que asume la regresión logística.
- El Random Forest supera a la clase mayoritaria en 8,25 puntos de accuracy (0.69 frente a 0.6075).
- Las métricas coinciden con `ml_service/models/model_card.json` (accuracy 0.69, ROC-AUC 0.7389).

## Aprendizaje no supervisado: K-Means

| k | Pacientes: inercia | Pacientes: silhouette | Stock: inercia | Stock: silhouette |
| --- | --- | --- | --- | --- |
| 2 | 992.4597 | 0.6353 | 771.9834 | 0.2891 |
| 3 | 599.6166 | 0.5027 | 576.2544 | 0.3177 |
| 4 | 480.8358 | 0.4505 | 397.4996 | 0.3572 |
| 5 | 404.7756 | 0.3464 | 351.8589 | 0.3332 |
| 6 | 333.6043 | 0.3573 | 314.9776 | 0.3376 |
| 7 | 291.5898 | 0.3325 | 277.5728 | 0.3129 |
| 8 | 262.3719 | 0.3306 | 251.0636 | 0.3084 |

Pacientes con k=3 (800 muestras), centroides en unidades originales:

| Cluster | Tamaño | total_citas | tasa_asistencia | dias_promedio_entre_citas | gasto_total_estimado |
| --- | --- | --- | --- | --- | --- |
| Frecuente y Puntual | 210 | 15.8 | 0.923 | 38.9857 | 757.6292 |
| Riesgo de Abandono / Inconstante | 399 | 4.5764 | 0.5708 | 167.1554 | 186.6555 |
| Atención Esporádica / Urgencias | 191 | 1.9738 | 0.3542 | 303.5288 | 74.9783 |

Stock con k=3 (350 muestras):

| Cluster | Tamaño | consumo_mensual | costo_unitario | dias_reabastecimiento |
| --- | --- | --- | --- | --- |
| Alta Rotación Crítica | 63 | 101.9403 | 22.8125 | 17.3175 |
| Consumo Estándar | 152 | 28.4299 | 33.0761 | 7.6711 |
| Baja Rotación | 135 | 21.7161 | 24.2762 | 22.1704 |

### Interpretación

- **k=3 no es el mejor silhouette en ninguno de los dos modelos.** En pacientes gana k=2 (0.6353 frente a 0.5027) y en stock gana k=4 (0.3572 frente a 0.3177). k=3 responde a las tres categorías que pide la especificación, no a una selección por métrica.
- En pacientes los tres grupos son reconocibles, porque el generador crea tres perfiles.
- En stock las tres variables se generan de forma independiente, sin grupos de origen. "Consumo Estándar" y "Baja Rotación" tienen consumos parecidos (28.4 y 21.7) y se diferencian sobre todo por los días de reabastecimiento.

## Límites conocidos

- **No hay datos reales.** Ninguna cifra permite afirmar que el sistema predice inasistencias de pacientes.
- En inferencia la edad se imputa siempre como 35 (`app/Domain/Services/CitaFeatureExtractor.php`), aunque `edad` es la tercera variable en importancia. La evaluación usa edades variables, así que no refleja esa condición; su efecto no se midió.
- La anticipación toma 7 días por defecto cuando no se conoce la fecha de reserva.
- Los nombres de los clusters se asignan ordenando solo por la primera variable (`total_citas` o `consumo_mensual`). "Alta Rotación Crítica" no considera costo ni reabastecimiento, y la etiqueta "Categoría A/B/C" de `/cluster/stock` no es un análisis ABC.
- El Random Forest usa `class_weight="balanced"` y no se calibró: los umbrales de riesgo (0.35 y 0.65) no deben leerse como probabilidades reales.
- La importancia por impureza favorece variables con muchos valores distintos.
- Los `.joblib` versionados se guardaron con scikit-learn 1.9.1; con 1.9.0 cargan con advertencias y reproducen las mismas métricas. `requirements.txt` no fija versiones y el `Dockerfile` (Python 3.11) vuelve a entrenar al construir, pero conserva el `model_card.json` versionado. Esa imagen no se verificó.
